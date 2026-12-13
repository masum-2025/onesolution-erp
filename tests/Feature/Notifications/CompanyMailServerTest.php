<?php

use App\Platform\Audit\AuditLog;
use App\Platform\Notifications\Contracts\SmtpConnector;
use App\Platform\Notifications\Models\CompanyMailServer;
use App\Platform\Notifications\NotificationCatalog;
use App\Platform\Notifications\Services\CompanyMailServers;
use App\Platform\Notifications\Services\MailSender;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/*
 * MAIL-CO: a company sends its own notices through its own mail server,
 * from its own address. Sign-in, billing and security mails never use it;
 * a broken server never stops a notice.
 */

beforeEach(function () {
    $this->smtp = new class implements SmtpConnector
    {
        /** @var array<string, list<string>> */
        public array $dns = ['smtp.sunrise.test' => ['203.0.113.10'], 'smtp.other.test' => ['198.51.100.7']];

        /** @var list<array{ip: string, email: Email}> */
        public array $sent = [];

        public ?string $fails = null;

        public function addresses(string $host): array
        {
            return $this->dns[$host] ?? [];
        }

        public function transport(CompanyMailServer $server, string $ip): TransportInterface
        {
            $outer = $this;

            return new class($outer, $ip) implements TransportInterface
            {
                public function __construct(private object $outer, private string $ip) {}

                public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
                {
                    if ($this->outer->fails !== null) {
                        throw new TransportException($this->outer->fails);
                    }
                    $this->outer->sent[] = ['ip' => $this->ip, 'email' => $message];

                    return null;
                }

                public function __toString(): string
                {
                    return 'fake://';
                }
            };
        }
    };
    app()->instance(SmtpConnector::class, $this->smtp);

    $this->w = tenancyWorld();
    $this->owner = createMember($this->w->c1);
    $this->token = orgToken($this->owner, $this->w->c1);
    $this->url = "http://localhost/api/organizations/{$this->w->c1->id}/mail-server";
    $this->values = [
        'base_version' => 0,
        'host' => 'smtp.sunrise.test',
        'port' => 587,
        'encryption' => 'starttls',
        'username' => 'notices@sunrise.test',
        'password' => 'S3cret-pass!',
        'from_address' => 'hr@sunrise.test',
        'from_name' => 'Sunrise HR',
        'reply_to' => null,
    ];
});

function platformMails(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()->all();
}

function sendNotice(object $test, bool $viaCompany = true): string
{
    return app(MailSender::class)->send($test->w->partnerA, 'worker@example.test', 'Absent 3 days', 'Please check.', null, 'en', $test->w->b1, $viaCompany);
}

it('saves the server, never shows the password, and uses it only after a test email went through', function () {
    $this->asToken($this->token)->getJson($this->url)->assertOk()
        ->assertJsonPath('data.allowed', true)->assertJsonPath('data.server', null)->assertJsonPath('data.version', 0);

    $response = $this->putJson($this->url, $this->values)->assertOk()
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.server.status', 'untested')
        ->assertJsonPath('data.server.in_use', false)
        ->assertJsonPath('data.server.password_set', true);
    expect($response->getContent())->not->toContain('S3cret-pass!')
        ->and(DB::table('company_mail_servers')->value('password'))->not->toContain('S3cret-pass!')
        ->and(CompanyMailServer::sole()->password)->toBe('S3cret-pass!');

    // Not tested yet: notices still go the usual way.
    expect(sendNotice($this))->toBe(config('mail.from.address'))->and($this->smtp->sent)->toBe([]);

    $this->postJson("{$this->url}/test")->assertOk()->assertJsonPath('data.server.status', 'active')->assertJsonPath('data.server.in_use', true);
    $test = $this->smtp->sent[0];
    expect($test['ip'])->toBe('203.0.113.10')
        ->and($test['email']->getTo()[0]->getAddress())->toBe($this->owner->email)
        ->and($test['email']->getFrom()[0]->getAddress())->toBe('hr@sunrise.test');

    // A branch's notice now leaves from the company's own address, through its own server.
    expect(sendNotice($this))->toBe('hr@sunrise.test')
        ->and($this->smtp->sent)->toHaveCount(2)
        ->and($this->smtp->sent[1]['email']->getFrom()[0]->getName())->toBe('Sunrise HR');

    $saved = AuditLog::where('action', 'organization.mail_server_saved')->sole();
    expect($saved->organization_id)->toBe($this->w->c1->id)
        ->and(json_encode([$saved->old_values, $saved->new_values]))->not->toContain('S3cret-pass!')
        ->and(AuditLog::where('action', 'organization.mail_server_tested')->count())->toBe(1);
});

it('keeps sign-in, billing and security mails on the platform way', function () {
    $catalog = app(NotificationCatalog::class);
    expect($catalog->companyMaySend('hrm.document_expiring'))->toBeTrue()
        ->and($catalog->companyMaySend('members.added'))->toBeTrue()
        ->and($catalog->companyMaySend('identity.password_changed'))->toBeFalse()
        ->and($catalog->companyMaySend('billing.invoice_issued'))->toBeFalse()
        ->and($catalog->companyMaySend('security.alert'))->toBeFalse();

    $this->asToken($this->token)->putJson($this->url, $this->values)->assertOk();
    $this->postJson("{$this->url}/test")->assertOk();

    expect(sendNotice($this, viaCompany: false))->toBe(config('mail.from.address'))
        ->and($this->smtp->sent)->toHaveCount(1)
        ->and(platformMails())->toHaveCount(1);
});

it('sends the notice the usual way when the server fails, and tells the company why', function () {
    $this->asToken($this->token)->putJson($this->url, $this->values)->assertOk();
    $this->postJson("{$this->url}/test")->assertOk();

    $this->smtp->fails = 'Expected response code "235" but got "535 Authentication failed for notices@sunrise.test with S3cret-pass!"';
    expect(sendNotice($this))->toBe(config('mail.from.address'))->and(platformMails())->toHaveCount(1);

    $state = $this->getJson($this->url)->assertOk()->assertJsonPath('data.server.status', 'failing')->json('data.server');
    expect($state['last_error'])->toContain('535')->not->toContain('S3cret-pass!')->not->toContain('notices@sunrise.test');

    // A failed test says so and names the reason; a send that works again puts it back in use.
    $this->postJson("{$this->url}/test")->assertUnprocessable()->assertJsonPath('code', 'mail_test_failed');
    $this->smtp->fails = null;
    expect(sendNotice($this))->toBe('hr@sunrise.test');
    $this->getJson($this->url)->assertJsonPath('data.server.status', 'active')->assertJsonPath('data.server.last_error', null);
});

it('never reaches a server inside a private network', function (array $ips, string $code) {
    $this->smtp->dns['smtp.inside.test'] = $ips;
    $this->asToken($this->token)->putJson($this->url, [...$this->values, 'host' => 'smtp.inside.test'])
        ->assertUnprocessable()->assertJsonPath('code', $code);
    expect(CompanyMailServer::count())->toBe(0);
})->with([
    [['127.0.0.1'], 'host_not_public'],
    [['10.0.0.5'], 'host_not_public'],
    [['203.0.113.10', '192.168.1.20'], 'host_not_public'],
    [['::1'], 'host_not_public'],
    [[], 'host_unknown'],
]);

it('checks the server again before each send, so a name that changes cannot point inside', function () {
    $this->asToken($this->token)->putJson($this->url, $this->values)->assertOk();
    $this->postJson("{$this->url}/test")->assertOk();

    $this->smtp->dns['smtp.sunrise.test'] = ['169.254.169.254'];
    expect(sendNotice($this))->toBe(config('mail.from.address'))->and($this->smtp->sent)->toHaveCount(1);
    $this->getJson($this->url)->assertJsonPath('data.server.status', 'failing');
});

it('refuses unsafe or unknown values', function (array $change, string $field) {
    $this->asToken($this->token)->putJson($this->url, [...$this->values, ...$change])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['host' => 'http://smtp.sunrise.test'], 'host'],
    [['host' => 'smtp.sunrise.test:587'], 'host'],
    [['port' => 8080], 'port'],
    [['encryption' => 'none'], 'encryption'],
    [['password' => ''], 'password'],
    [['from_address' => 'nobody'], 'from_address'],
    [['from_name' => "HR\r\nBcc: x@y.test"], 'from_name'],
    [['organization_id' => '01m7g3q62h794nb2yv1x0bm88a'], 'organization_id'],
    [['status' => 'active'], 'status'],
]);

it('keeps the password when left empty, asks for a new test after a change, and refuses an old version', function () {
    $this->asToken($this->token)->putJson($this->url, $this->values)->assertOk();
    $this->postJson("{$this->url}/test")->assertOk();

    // Only the sender name: still in use, same password.
    $this->putJson($this->url, [...$this->values, 'base_version' => 1, 'password' => null, 'from_name' => 'Sunrise People'])->assertOk()
        ->assertJsonPath('data.server.status', 'active');
    expect(CompanyMailServer::sole()->password)->toBe('S3cret-pass!');

    // Another server: tested again before use.
    $this->putJson($this->url, [...$this->values, 'base_version' => 2, 'password' => '', 'host' => 'smtp.other.test'])->assertOk()
        ->assertJsonPath('data.server.status', 'untested')->assertJsonPath('data.server.in_use', false);
    $this->putJson($this->url, [...$this->values, 'base_version' => 1])->assertStatus(409)->assertJsonPath('code', 'mail_server_version_conflict');

    $this->deleteJson($this->url)->assertOk()->assertJsonPath('data.server', null);
    expect(AuditLog::where('action', 'organization.mail_server_removed')->count())->toBe(1);
});

it('is seen and changed only by people who manage the company', function () {
    $staff = createMember($this->w->c1, MembershipType::Staff);
    $this->asToken(orgToken($staff, $this->w->c1))->getJson($this->url)->assertForbidden()->assertJsonPath('code', 'mail_server_forbidden');
    $this->putJson($this->url, $this->values)->assertForbidden();
    $this->postJson("{$this->url}/test")->assertForbidden();

    // Someone who owns only a branch does not reach the company's server.
    $branch = createMember($this->w->b1);
    $this->asToken(orgToken($branch, $this->w->b1))->putJson("http://localhost/api/organizations/{$this->w->b1->id}/mail-server", $this->values)->assertForbidden();
    expect(CompanyMailServer::count())->toBe(0);
});

it('keeps other clients and the partner console out', function () {
    $this->asToken($this->token)->putJson($this->url, $this->values)->assertOk();

    $this->asToken(orgToken(createMember($this->w->g2), $this->w->g2))->getJson($this->url)->assertNotFound();
    $this->putJson($this->url, [...$this->values, 'base_version' => 1])->assertNotFound();
    $this->deleteJson($this->url)->assertNotFound();
    $this->asToken(partnerToken(createPartnerStaff($this->w->partnerA, PartnerUserRole::Owner), $this->w->partnerA))
        ->putJson($this->url, [...$this->values, 'base_version' => 1]);
    expect(CompanyMailServer::sole()->version)->toBe(1)
        // Another company's notices never use it.
        ->and(app(CompanyMailServers::class)->usableFor($this->w->c2))->toBeNull();
});

it('follows the provider\'s rule: off means no new server and none in use', function () {
    $this->asToken($this->token)->putJson($this->url, $this->values)->assertOk();
    $this->postJson("{$this->url}/test")->assertOk();

    partnerRule($this->w->partnerA, 'mail.company_smtp_allowed', false);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.allowed', false)->assertJsonPath('data.server.in_use', false);
    $this->putJson($this->url, [...$this->values, 'base_version' => 1])->assertForbidden()->assertJsonPath('code', 'company_smtp_not_allowed');
    $this->postJson("{$this->url}/test")->assertForbidden();
    expect(sendNotice($this))->toBe(config('mail.from.address'));
});
