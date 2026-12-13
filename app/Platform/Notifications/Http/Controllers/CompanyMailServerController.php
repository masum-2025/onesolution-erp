<?php

namespace App\Platform\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Branding\BrandResolver;
use App\Platform\Branding\Exceptions\BrandingException;
use App\Platform\Notifications\Exceptions\NotificationException;
use App\Platform\Notifications\Http\Requests\CompanyMailServerRequest;
use App\Platform\Notifications\Models\CompanyMailServer;
use App\Platform\Notifications\Services\CompanyMailServers;
use App\Platform\Notifications\Services\MailSender;
use App\Platform\Notifications\Services\Mask;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A company's own mail server (MAIL-CO), in its General settings. Only
 * people holding organizations.manage at the company see or change it; the
 * password is never sent back.
 */
class CompanyMailServerController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(private CompanyMailServers $servers, private MailSender $mail, private BrandResolver $brands) {}

    public function show(string $organization): JsonResponse
    {
        return response()->json(['data' => $this->state($this->company($organization))]);
    }

    public function update(CompanyMailServerRequest $request, string $organization): JsonResponse
    {
        $company = $this->company($organization);
        $this->servers->save($company, $request->integer('base_version'), $request->safe()->except('base_version'), $request->user());

        return response()->json(['data' => $this->state($company), 'message' => __('notifications.messages.mail_server_saved')]);
    }

    public function destroy(Request $request, string $organization): JsonResponse
    {
        $company = $this->company($organization);
        $this->servers->remove($company, $request->user());

        return response()->json(['data' => $this->state($company), 'message' => __('notifications.messages.mail_server_removed')]);
    }

    /** A test mail to the person asking, through the company's server only. */
    public function test(Request $request, string $organization): JsonResponse
    {
        $company = $this->company($organization);
        $server = $this->servers->of($company) ?? throw NotificationException::noMailServer();
        $locale = app()->getLocale();
        $name = (string) $company->displayName($locale);
        $to = (string) $request->user()->email;
        $body = __('notifications.test.company_body', ['company' => $name], $locale);
        ['html' => $html, 'text' => $text] = $this->mail->render($company->partner, $body, null, $locale, $this->brands->for($company->partner, $company));

        $email = $this->mail->email(
            ['address' => $server->from_address, 'name' => $server->from_name ?? $name, 'reply_to' => $server->reply_to],
            $to,
            __('notifications.test.company_subject', ['company' => $name], $locale),
            $text,
            $html,
        );
        $this->servers->test($company, $email, $request->user());

        return response()->json(['data' => $this->state($company), 'message' => __('notifications.messages.mail_server_tested', ['to' => Mask::email($to)])]);
    }

    /** The company of a unit the person manages; a branch's own people see nothing here. */
    private function company(string $organization): Organization
    {
        $company = $this->servers->companyOf($this->findVisible($organization)) ?? throw BrandingException::notCompany();
        if (! Gate::allows('organizations.manage', $company)) {
            throw NotificationException::mailServerForbidden();
        }

        return $company;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Organization $company): array
    {
        $server = $this->servers->of($company);

        return [
            'company' => ['id' => $company->getKey(), 'name' => $company->texts('name')],
            'allowed' => $this->servers->allowed($company),
            'version' => $server?->version ?? 0,
            'ports' => CompanyMailServer::PORTS,
            'server' => $server === null ? null : [
                ...$this->servers->shown($server),
                'password_set' => true,
                'status' => $server->status,
                'in_use' => $server->inUse() && $this->servers->allowed($company),
                'tested_at' => $server->tested_at?->toIso8601String(),
                'failed_at' => $server->failed_at?->toIso8601String(),
                'last_error' => $server->last_error,
            ],
        ];
    }
}
