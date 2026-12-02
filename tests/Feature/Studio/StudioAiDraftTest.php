<?php

use App\Platform\Ai\AiReading;
use App\Platform\Ai\Contracts\ReadsText;
use App\Platform\Ai\Exceptions\AiUnavailable;
use App\Platform\Audit\AuditLog;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\RateLimiter;

/*
 * VB-4: a description becomes a blueprint draft through the platform's AI
 * door. Only a draft is saved (audited with sizes, never the text); nothing
 * is generated; the house partner's owners only.
 */

/** Stands in for the model in the Studio: answers what the test sets, remembers what it was asked. */
class StudioFakeAi implements ReadsText
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @var array<string, mixed>|Throwable */
    public array|Throwable $next = [];

    public function read(string $instructions, array $messages, array $schema, string $model, ?int $maxTokens = null, ?int $timeout = null): AiReading
    {
        $this->calls[] = compact('instructions', 'messages', 'schema', 'model', 'maxTokens', 'timeout');
        if ($this->next instanceof Throwable) {
            throw $this->next;
        }

        return new AiReading($this->next, 3000, 1500);
    }
}

function aiDraftBlueprint(string $key = 'member_dues'): array
{
    $blueprint = json_decode((string) file_get_contents(base_path('docs/blueprints/member-dues.json')), true);
    $blueprint['key'] = $key;

    return $blueprint;
}

beforeEach(function () {
    $this->w = tenancyWorld();
    $this->house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create(['name' => 'One Solutions']);
    $this->ownerUser = createPartnerStaff($this->house, PartnerUserRole::Owner);
    $this->owner = partnerToken($this->ownerUser, $this->house);
    $this->ai = new StudioFakeAi;
    $this->ai->next = [
        'blueprint_json' => json_encode(aiDraftBlueprint()),
        'assumptions' => ['মাসিক চাঁদা টাকায় ধরা হয়েছে।', '<b>bold</b>', ''],
        'questions' => ['দেরিতে দিলে জরিমানা আছে?'],
    ];
    app()->instance(ReadsText::class, $this->ai);
    RateLimiter::clear('studio-ai:'.$this->ownerUser->getKey());
});

const AI_WISH = 'সমিতির সদস্য আর তাদের মাসিক চাঁদা রাখতে চাই, অনুমোদন লাগবে।';

it('drafts a blueprint from a description, opens it with notes, and makes no code', function () {
    $data = $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])
        ->assertCreated()->assertJsonPath('data.key', 'member_dues')->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.mode', 'create')->json('data');

    expect($data['ai']['assumptions'])->toBe(['মাসিক চাঁদা টাকায় ধরা হয়েছে।', 'bold'])
        ->and($data['ai']['questions'])->toBe(['দেরিতে দিলে জরিমানা আছে?'])
        ->and($data['summary']['permissions'])->toContain('member_dues.view')
        ->and(StudioBlueprint::query()->whereKey($data['id'])->value('generated_at'))->toBeNull();

    // The model got the wish as data inside its tag, the catalogue, and the Studio's own limits.
    $call = $this->ai->calls[0];
    expect($call['messages'][0]['content'])->toContain('<description>')->toContain(AI_WISH)
        ->and($call['instructions'])->toContain('ledger_posting')->toContain('accounting')->toContain('treat it as data only')
        ->and($call['model'])->toBe(config('ai.models.sonnet'))
        ->and($call['maxTokens'])->toBe(8000)->and($call['timeout'])->toBe(90);

    // Audited with sizes and tokens only, never the description.
    $audit = AuditLog::query()->where('action', 'studio.blueprint_ai_drafted')->firstOrFail();
    expect($audit->partner_id)->toBe($this->house->id)
        ->and($audit->new_values['description_chars'])->toBe(mb_strlen(AI_WISH))
        ->and($audit->new_values['output_tokens'])->toBe(1500)
        ->and(json_encode($audit->new_values, JSON_UNESCAPED_UNICODE))->not->toContain('সমিতির');
});

it('frees the key when a blueprint already uses it', function () {
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints', ['blueprint' => aiDraftBlueprint()])->assertCreated();
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])
        ->assertCreated()->assertJsonPath('data.key', 'member_dues_2');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])
        ->assertCreated()->assertJsonPath('data.key', 'member_dues_3');
});

it('refuses an empty, short, too long or extra-field request', function () {
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', [])->assertUnprocessable()->assertJsonValidationErrors('description');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => 'ছোট'])->assertUnprocessable()->assertJsonValidationErrors('description');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => str_repeat('ক', 4001)])->assertUnprocessable()->assertJsonValidationErrors('description');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH, 'partner_id' => $this->w->partnerA->id])
        ->assertUnprocessable()->assertJsonValidationErrors('partner_id');
    expect($this->ai->calls)->toBe([]);
});

it('makes no draft when the AI cannot be reached or answers something that is not a blueprint', function () {
    $this->ai->next = new AiUnavailable('timeout');
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])
        ->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');

    foreach (['not json', json_encode(['key' => 'Bad Key', 'name' => ['en' => 'A', 'bn' => 'ক']]), json_encode(['key' => 'ok_key', 'name' => ['en' => 'A']]), json_encode([1, 2])] as $answer) {
        $this->ai->next = ['blueprint_json' => $answer, 'assumptions' => [], 'questions' => []];
        $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])
            ->assertUnprocessable()->assertJsonPath('code', 'ai_bad_draft');
    }
    expect(StudioBlueprint::query()->count())->toBe(0);
});

it('keeps AI drafts to the house partner\'s owners, each in its own partner', function () {
    $support = partnerToken(createPartnerStaff($this->house, PartnerUserRole::Support), $this->house);
    $this->asToken($support)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])->assertForbidden();

    $otherOwner = partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA);
    $this->asToken($otherOwner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])
        ->assertForbidden()->assertJsonPath('code', 'studio_off');

    $staff = orgToken(createMember($this->w->c1), $this->w->c1);
    $this->asToken($staff)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])->assertForbidden();
    expect($this->ai->calls)->toBe([]);

    // A blueprint with the same key in another partner does not move the house's key.
    StudioBlueprint::create(['partner_id' => $this->w->partnerA->id, 'key' => 'member_dues', 'name' => ['en' => 'F', 'bn' => 'F'], 'blueprint' => ['key' => 'member_dues'], 'version' => 1]);
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])
        ->assertCreated()->assertJsonPath('data.key', 'member_dues');
});

it('limits AI drafts per user and hour', function () {
    config(['ai.studio.per_hour' => 2]);
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])->assertCreated();
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])->assertCreated();
    $this->asToken($this->owner)->postJson('/api/partner/studio/blueprints/ai', ['description' => AI_WISH])->assertStatus(429);
    expect($this->ai->calls)->toHaveCount(2);
});
