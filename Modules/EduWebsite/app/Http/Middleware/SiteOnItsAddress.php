<?php

namespace Modules\EduWebsite\Http\Middleware;

use App\Platform\Partners\HostContext;
use App\Platform\Sites\SiteResolver;
use Closure;
use Illuminate\Http\Request;
use Modules\EduWebsite\Http\Controllers\PublicSiteController;
use Modules\EduWebsite\Services\Sites;
use Symfony\Component\HttpFoundation\Response;

/**
 * "/s/{slug}" on a client's own domain opens that client's websites only, and on a
 * partner's domain that partner's clients' only (SHOW-5a); the platform's address opens all.
 */
class SiteOnItsAddress
{
    public function __construct(private SiteResolver $resolver, private HostContext $host) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->host->isPlatform()) {
            $company = $this->resolver->find(Sites::MODULE, strtolower((string) $request->route('slug')))?->organization;
            if ($company === null || ! $this->host->allowsOrganization($company)) {
                return app(PublicSiteController::class)->unavailable();
            }
        }

        return $next($request);
    }
}
