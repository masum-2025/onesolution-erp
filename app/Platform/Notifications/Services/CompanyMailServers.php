<?php

namespace App\Platform\Notifications\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Branding\Services\CompanyProfiles;
use App\Platform\Notifications\Contracts\SmtpConnector;
use App\Platform\Notifications\Exceptions\NotificationException;
use App\Platform\Notifications\Models\CompanyMailServer;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * A company's own mail server (MAIL-CO). Its notices go out through it once a
 * test mail went through; when a send fails the mail goes the platform's way
 * and the server is marked failing for the company's admin to see. Sign-in
 * codes and password mails never use it (a broken server must not lock
 * anyone out). Only public addresses are ever reached.
 */
class CompanyMailServers
{
    /** Fields whose change means the server must be tested again. */
    private const CONNECTION = ['host', 'port', 'encryption', 'username', 'from_address'];

    public function __construct(
        private SmtpConnector $connector,
        private CompanyProfiles $companies,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    public function companyOf(Organization $unit): ?Organization
    {
        return $this->companies->companyOf($unit);
    }

    public function of(Organization $company): ?CompanyMailServer
    {
        return CompanyMailServer::query()->where('organization_id', $company->getKey())->first();
    }

    /** Whether the company's plan and provider let it use its own server. */
    public function allowed(Organization $company): bool
    {
        return (bool) $this->rules->get('mail.company_smtp_allowed', $this->contexts->forOrganization($company));
    }

    /** The server a notice of this unit goes through, or null for the usual way. */
    public function usableFor(Organization $unit): ?CompanyMailServer
    {
        $company = $this->companyOf($unit);
        if ($company === null) {
            return null;
        }
        $server = $this->of($company);

        return $server !== null && $server->inUse() && $this->allowed($company) ? $server : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function save(Organization $company, int $baseVersion, array $values, User $actor): CompanyMailServer
    {
        if (! $this->allowed($company)) {
            throw NotificationException::companySmtpNotAllowed();
        }
        $values['host'] = mb_strtolower(trim((string) $values['host']));
        $this->publicAddress($values['host']);

        return DB::transaction(function () use ($company, $baseVersion, $values, $actor) {
            $server = CompanyMailServer::query()->where('organization_id', $company->getKey())->lockForUpdate()->first();
            $current = $server?->version ?? 0;
            if ($current !== $baseVersion) {
                throw NotificationException::mailServerVersionConflict($current);
            }
            $old = $server === null ? [] : $this->shown($server);
            $server ??= (new CompanyMailServer)->forceFill(['organization_id' => $company->getKey(), 'version' => 0]);

            // An empty password keeps the one saved; a new server needs one (checked by the request).
            if (($values['password'] ?? '') === '') {
                unset($values['password']);
            }
            $server->fill($values);
            $retest = ! $server->exists || $server->isDirty([...self::CONNECTION, 'password']);
            if ($retest) {
                $server->forceFill(['status' => CompanyMailServer::UNTESTED, 'tested_at' => null, 'failed_at' => null, 'last_error' => null]);
            }
            $passwordChanged = $server->isDirty('password');
            $server->forceFill(['version' => $current + 1, 'updated_by' => $actor->getKey()])->save();

            $this->audit->record(
                action: 'organization.mail_server_saved',
                target: $server,
                old: $old,
                new: [...$this->shown($server), 'password_changed' => $passwordChanged],
                actor: $actor,
                organizationId: $company->getKey(),
                partnerId: $company->partner_id,
            );

            return $server;
        });
    }

    public function remove(Organization $company, User $actor): void
    {
        $server = $this->of($company) ?? throw NotificationException::noMailServer();
        $old = $this->shown($server);
        $server->delete();

        $this->audit->record(action: 'organization.mail_server_removed', target: $server, old: $old, actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);
    }

    /**
     * Sends $email through the company's server as a test; on success the
     * server is used from the next notice on.
     */
    public function test(Organization $company, Email $email, User $actor): CompanyMailServer
    {
        if (! $this->allowed($company)) {
            throw NotificationException::companySmtpNotAllowed();
        }
        $server = $this->of($company) ?? throw NotificationException::noMailServer();
        $error = $this->attempt($server, $email);

        $server->forceFill($error === null
            ? ['status' => CompanyMailServer::ACTIVE, 'tested_at' => now(), 'failed_at' => null, 'last_error' => null]
            // A server that never passed stays untested; one in use is marked failing.
            : ['status' => $server->tested_at === null ? CompanyMailServer::UNTESTED : CompanyMailServer::FAILING, 'failed_at' => now(), 'last_error' => $error])->save();

        $this->audit->record(action: 'organization.mail_server_tested', target: $server, new: ['passed' => $error === null], actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);

        if ($error !== null) {
            throw NotificationException::mailTestFailed($error);
        }

        return $server;
    }

    /**
     * Sends one notice through the server. False when it failed: the caller
     * sends it the platform's way, and the company's admin sees why.
     */
    public function deliver(CompanyMailServer $server, Email $email): bool
    {
        $error = $this->attempt($server, $email);
        if ($error === null) {
            if ($server->status !== CompanyMailServer::ACTIVE) {
                $server->forceFill(['status' => CompanyMailServer::ACTIVE, 'failed_at' => null, 'last_error' => null])->save();
            }

            return true;
        }

        $server->forceFill(['status' => CompanyMailServer::FAILING, 'failed_at' => now(), 'last_error' => $error])->save();
        Log::warning('A company mail server failed; the notice went the platform way.', ['organization_id' => $server->organization_id, 'error' => $error]);

        return false;
    }

    /** The first address of a public host; refuses names pointing inside a network. */
    public function publicAddress(string $host): string
    {
        $addresses = $this->connector->addresses($host);
        if ($addresses === []) {
            throw NotificationException::hostUnknown();
        }
        foreach ($addresses as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw NotificationException::hostNotPublic();
            }
        }

        return $addresses[0];
    }

    /**
     * What the screen and the audit log show: never the password.
     *
     * @return array<string, mixed>
     */
    public function shown(CompanyMailServer $server): array
    {
        return [
            'host' => $server->host,
            'port' => $server->port,
            'encryption' => $server->encryption,
            'username' => $server->username,
            'from_address' => $server->from_address,
            'from_name' => $server->from_name,
            'reply_to' => $server->reply_to,
        ];
    }

    /** Null when sent; otherwise a short reason without addresses or secrets. */
    private function attempt(CompanyMailServer $server, Email $email): ?string
    {
        try {
            $ip = $this->publicAddress($server->host);
            $this->connector->transport($server, $ip)->send($email, Envelope::create($email));

            return null;
        } catch (NotificationException $exception) {
            return $exception->userMessage();
        } catch (Throwable $exception) {
            return $this->reason($exception, $server);
        }
    }

    private function reason(Throwable $exception, CompanyMailServer $server): string
    {
        $message = str_replace([$server->password, $server->username], '***', $exception->getMessage());
        $message = (string) preg_replace('/[^\s<>"@]+@[^\s<>"@]+/', '***', $message);

        return mb_substr(trim($message) !== '' ? $message : class_basename($exception), 0, 300);
    }
}
