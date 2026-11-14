<?php

namespace App\Platform\Install\Http;

use App\Platform\Install\Installation;
use App\Platform\Install\Installer;
use App\Platform\Install\InstallException;
use App\Platform\Install\InstallSettings;
use App\Platform\Install\Requirements;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The web installer: one page, no JavaScript, works on any shared host.
 */
class InstallController
{
    public function __construct(private readonly Installer $installer, private readonly Requirements $requirements) {}

    public function show(Request $request): Response
    {
        // Makes the token file now, so the page can say where to find it.
        app(Installation::class)->token();
        $defaults = InstallSettings::defaults();
        $defaults['app_url'] = $request->getSchemeAndHttpHost().rtrim($request->getBasePath(), '/');
        $defaults['locale'] = in_array($request->query('lang'), ['bn', 'en'], true) ? $request->query('lang') : $defaults['locale'];

        return $this->page($defaults);
    }

    public function submit(InstallRequest $request): Response
    {
        $settings = InstallSettings::from($request->validated());
        $values = $settings->publicValues();

        if (! $this->requirements->passed()) {
            return $this->page($values, ['install' => [__('install.errors.requirements')]], status: 422);
        }

        try {
            if ($request->input('action') === 'check') {
                $users = $this->installer->checkDatabase($settings);
                $this->installer->checkRedis($settings);

                return $this->page($values, notice: __($users > 0 ? 'install.notices.database_has_users' : 'install.notices.database_ok'));
            }

            $owner = $this->installer->run($settings, $request->file('logo'));
        } catch (InstallException $e) {
            $message = __($e->getMessage()).($e->detail ? ' ('.$e->detail.')' : '');

            return $this->page($values, [$e->field => [$message]], status: 422);
        }

        return $this->page($values, done: ['email' => $owner->email, 'url' => $settings->get('app_url')]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, list<string>>  $errors
     * @param  array{email: string, url: string}|null  $done
     */
    public function page(array $values, array $errors = [], ?string $notice = null, ?array $done = null, int $status = 200): Response
    {
        app()->setLocale((string) ($values['locale'] ?? 'bn'));

        return response()->view('install.index', [
            'values' => $values,
            'errors' => $errors,
            'notice' => $notice,
            'done' => $done,
            'checks' => $this->requirements->checks(),
            'ready' => $this->requirements->passed(),
            'tokenFile' => Installation::TOKEN,
        ], $status)->withHeaders([
            // No scripts at all; inline styles and same-origin images only.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
