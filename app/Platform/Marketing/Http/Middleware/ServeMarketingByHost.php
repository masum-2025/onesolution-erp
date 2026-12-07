<?php

namespace App\Platform\Marketing\Http\Middleware;

use App\Platform\Install\Installation;
use App\Platform\Marketing\Http\Controllers\PublicWebsiteController;
use App\Platform\Marketing\Models\Site;
use App\Platform\Partners\Services\HostResolver;
use App\Platform\Support\AppPath;
use App\Platform\Tenancy\Models\Partner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Company websites answer their hosts here, before anything of the app runs:
 * - the platform's marketing hosts (config marketing.hosts): the house
 *   partner's site;
 * - a partner's verified domain that serves "website" (MKT-3c): that
 *   partner's site, never another's and never the app.
 * "www." typed or left out (SHOW-1) goes on to the configured address.
 * Reading only (GET, HEAD), except the contact form's post. Every other host
 * passes through untouched (ResolveHost decides).
 */
class ServeMarketingByHost
{
    /** Where the platform's own site lives inside the app's address. */
    public const IN_APP = 'site';

    public function __construct(private HostResolver $hosts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        if (($twin = $this->wwwTwin($host)) !== null && ($request->isMethod('GET') || $request->isMethod('HEAD'))) {
            return redirect()->away(str_replace('://'.$host, '://'.$twin, strtolower($request->getSchemeAndHttpHost())).$request->getRequestUri(), 301);
        }
        // SHOW-1: a website host may also point at a copy that lives in a folder; its links keep the folder.
        $folder = rtrim((string) preg_replace('#/index\.php$#', '', $request->getBaseUrl()), '/');
        [$partnerId, $path, $base] = [$this->partnerFor($host, $request), trim($request->path(), '/'), $folder];
        if ($partnerId === null && ($inApp = $this->onAppHost($host, $path)) !== null) {
            // RELEASE-2: the platform's own site inside the app's address ("/site/…", folder kept),
            // for a copy with one address only (shared host, folder, localhost).
            [$partnerId, $path, $base] = [Partner::query()->where('is_house', true)->value('id') ?? false, $inApp, AppPath::base().'/'.self::IN_APP];
        }
        if ($partnerId === null) {
            return $next($request);
        }
        // Reading only, except the contact form's post (MKT-3b).
        $contact = $request->isMethod('POST') && $path === 'contact';
        if (! $contact && ! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return response('', 405, ['Allow' => 'GET, HEAD']);
        }
        // A plain form post only (no files, no JSON).
        if ($contact && ! str_starts_with(strtolower((string) $request->header('Content-Type')), 'application/x-www-form-urlencoded')) {
            return response('', 415);
        }
        $site = $partnerId === false ? null : Site::query()->where('partner_id', $partnerId)->first();
        if ($site === null) {
            return response()->view('marketing.unavailable', [], 404)->header('Cache-Control', 'no-store');
        }

        if ($contact) {
            return app(PublicWebsiteController::class)->contact($request, $site, $base);
        }

        return app(PublicWebsiteController::class)->serve($request, $site, $path, $base);
    }

    /** The configured app or website host this one is with "www." added or left out, or null. Only configured names, never a guess. */
    private function wwwTwin(string $host): ?string
    {
        $known = [...$this->marketingHosts(), ...$this->hosts->platformHosts()];
        $twin = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;

        return ! in_array($host, $known, true) && in_array($twin, $known, true) && $this->hosts->activeDomain($host) === null ? $twin : null;
    }

    /** @return list<string> */
    private function marketingHosts(): array
    {
        return array_values(array_filter(array_map(fn ($item) => strtolower(trim($item)), explode(',', (string) config('marketing.hosts')))));
    }

    /** The site's path under "/site" on one of the app's own hosts, or null (not there, or turned off, or not installed yet). */
    private function onAppHost(string $host, string $path): ?string
    {
        if ($path !== self::IN_APP && ! str_starts_with($path, self::IN_APP.'/')) {
            return null;
        }
        if (! config('marketing.on_app_host') || ! $this->hosts->isPlatformHost($host) || app(Installation::class)->pending()) {
            return null;
        }

        return trim(substr($path, strlen(self::IN_APP)), '/');
    }

    /**
     * Whose website this host shows: a partner id, false for a website host
     * without a site (no house partner yet), null when it is not a website host.
     */
    private function partnerFor(string $host, Request $request): string|false|null
    {
        if (in_array($host, $this->marketingHosts(), true)) {
            return Partner::query()->where('is_house', true)->value('id') ?? false;
        }
        // The app's own hosts and the health check never show a website.
        if ($this->hosts->isPlatformHost($host) || $request->is('up')) {
            return null;
        }
        $domain = $this->hosts->activeDomain($host);

        return $domain !== null && $domain->servesWebsite() && $domain->organization_id === null ? $domain->partner_id : null;
    }
}
