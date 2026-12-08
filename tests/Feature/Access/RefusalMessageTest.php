<?php

use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
 * SHOW-4: a refused action says which permission is missing, who can give it
 * and how, without telling anyone something that is not theirs to know.
 */

beforeEach(function () {
    $this->w = tenancyWorld();
    toggles()->enable($this->w->g1, 'payroll', 'Test setup');

    Route::middleware(['api', 'auth:sanctum', 'org'])->group(function () {
        Route::get('/api/test/view', fn () => Gate::authorize('payroll.view') ? ['ok' => true] : null);
        Route::get('/api/test/run', fn () => Gate::authorize('payroll.run') ? ['ok' => true] : null);
        Route::get('/api/test/any', function () {
            abort_unless(Gate::any(['payroll.view', 'payroll.run']), 403);
        });
        Route::get('/api/test/own-reason', function () {
            Gate::allows('payroll.view');
            abort(403, 'The books are closed.');
        });
        Route::get('/api/test/after-allowed', function () {
            Gate::allows('payroll.view');
            Gate::allows('payroll.run');
            abort(403);
        });
    });
});

it('names the missing permission, who can give it and where', function () {
    $owner = createMember($this->w->c1);
    $token = orgToken(createMember($this->w->c1, MembershipType::Staff), $this->w->c1);

    $answer = $this->asToken($token)->getJson('/api/test/view')->assertForbidden()
        ->assertJsonPath('code', 'permission_missing')
        ->assertJsonPath('missing.0.key', 'payroll.view')
        ->assertJsonMissingPath('trace');

    expect($answer->json('message'))
        ->toContain(__('payroll::permissions.view'))->toContain('owner or administrator')->toContain('Roles & permissions')
        ->not->toContain($owner->name)->not->toContain($owner->email);
});

it('answers in Bangla', function () {
    $token = orgToken(createMember($this->w->c1, MembershipType::Staff), $this->w->c1);

    $message = $this->asToken($token)->getJson('/api/test/view', ['X-Locale' => 'bn'])->assertForbidden()->json('message');

    expect($message)->toContain(__('payroll::permissions.view', [], 'bn'))->toContain('মালিক বা অ্যাডমিন');
});

it('lists the permissions when any one of them is enough', function () {
    $token = orgToken(createMember($this->w->c1, MembershipType::Staff), $this->w->c1);

    $this->asToken($token)->getJson('/api/test/any')->assertForbidden()
        ->assertJsonPath('code', 'permission_missing')
        ->assertJsonPath('missing.*.key', ['payroll.view', 'payroll.run']);
    $this->asToken($token)->getJson("/api/organizations/{$this->w->c1->id}/roles")->assertForbidden()
        ->assertJsonPath('missing.*.key', ['roles.manage', 'members.manage']);
});

it('names the rule permission when a setting may not be changed', function () {
    $token = orgToken(createMember($this->w->c1, MembershipType::Staff), $this->w->c1);

    $this->asToken($token)->putJson("/api/organizations/{$this->w->c1->id}/rules/access.separation_of_duties", ['mode' => 'set', 'value' => [], 'reason' => 'Try it out'])
        ->assertForbidden()->assertJsonPath('code', 'permission_missing')->assertJsonPath('missing.0.key', 'rules.edit.core');
});

it('says a module is off instead of asking for a permission', function () {
    toggles()->disable($this->w->c1, 'payroll', 'Test setup', confirm: true);
    $token = orgToken(createMember($this->w->c1), $this->w->c1);

    $this->asToken($token)->getJson('/api/test/view')->assertForbidden()
        ->assertJsonPath('code', 'module_disabled')->assertJsonPath('missing', []);
});

it('explains a separation-of-duties pair to an owner and to staff', function () {
    $this->asToken(orgToken(createMember($this->w->c1), $this->w->c1))->getJson('/api/test/run')->assertForbidden()
        ->assertJsonPath('code', 'permission_separated')
        ->assertJsonPath('message', __('access.refused.separated_owner', ['permission' => __('payroll::permissions.run'), 'other' => __('payroll::permissions.approve')]));

    $approver = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['payroll.approve'], 'Checker'));
    $this->asToken(orgToken($approver, $this->w->c1))->getJson('/api/test/run')->assertForbidden()
        ->assertJsonPath('message', __('access.refused.separated', ['permission' => __('payroll::permissions.run'), 'other' => __('payroll::permissions.approve')]));
});

it('tells a branch administrator that the company is outside their branch', function () {
    $admin = staffWithRoles($this->w->b1, makeRole($this->w->c1, ['organizations.manage'], 'Branch admin'));

    $this->asToken(orgToken($admin, $this->w->b1))->patchJson("/api/organizations/{$this->w->c1->id}", ['name' => ['en' => 'Taken']])
        ->assertForbidden()->assertJsonPath('code', 'outside_unit')
        ->assertJsonPath('message', __('access.refused.outside_unit', ['organization' => $this->w->b1->displayName('en')]));
});

it('tells portal members nothing about permissions', function () {
    $token = orgToken(createMember($this->w->c1, MembershipType::Portal), $this->w->c1);

    foreach (['view', 'any'] as $path) {
        $answer = $this->asToken($token)->getJson("/api/test/{$path}")->assertForbidden()->assertJsonMissingPath('missing');
        expect($answer->json('message'))->not->toContain(__('payroll::permissions.view'));
    }
});

it('never explains another company or another partner: they are not found', function () {
    $token = orgToken(createMember($this->w->c1, MembershipType::Staff), $this->w->c1);

    // A sibling company, then every organization of another partner.
    $foreign = Organization::withoutGlobalScopes()->where('partner_id', '!=', $this->w->c1->partner_id)->pluck('id');
    expect($foreign)->not->toBeEmpty();
    foreach ([$this->w->c2->id, ...$foreign] as $id) {
        $this->asToken($token)->getJson("/api/organizations/{$id}/roles")->assertNotFound()->assertJsonMissingPath('missing');
    }
});

it('leaves a refusal with its own reason, or after an allowed check, as it is', function () {
    $token = orgToken(createMember($this->w->c1, MembershipType::Staff), $this->w->c1);
    $this->asToken($token)->getJson('/api/test/own-reason')->assertForbidden()
        ->assertJsonPath('message', 'The books are closed.')->assertJsonMissingPath('missing');

    $runner = staffWithRoles($this->w->c1, makeRole($this->w->c1, ['payroll.run'], 'Runner'));
    $this->asToken(orgToken($runner, $this->w->c1))->getJson('/api/test/after-allowed')->assertForbidden()->assertJsonMissingPath('missing');
});
