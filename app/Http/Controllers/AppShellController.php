<?php

namespace App\Http\Controllers;

use App\Platform\Branding\BrandResolver;
use App\Platform\Identity\Services\SignupGate;
use App\Platform\Localization\LocalizationState;
use App\Platform\Marketing\Http\Controllers\PublicWebsiteController;
use App\Platform\Marketing\Http\Middleware\ServeMarketingByHost;
use App\Platform\Marketing\Services\Websites;
use App\Platform\Partners\HostContext;
use App\Platform\Sites\OrganizationWebsites;
use App\Platform\Support\AppPath;
use App\Platform\Support\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The single page that boots the browser app. It holds no user data: the
 * app asks /api/me after loading. The brand is the one of the address: a
 * partner's verified domain shows only that partner's brand.
 */
class AppShellController extends Controller
{
    public function __invoke(BrandResolver $brands, HostContext $host, SignupGate $signup, LocaleResolver $locales, LocalizationState $localization, Request $request, Websites $websites, PublicWebsiteController $website, OrganizationWebsites $clientSites): Response
    {
        // MKT-6: a guest opening the address itself sees the company website first (it links to sign-in).
        if ($request->path() === '/' && ! Auth::guard('web')->check() && ($home = $websites->homeFor($host)) !== null) {
            if ($home['address'] !== null) {
                return redirect()->away($home['address']);
            }
            // SHOW-1: a copy with one address shows it right here; never kept, so "/" is the app after signing in.
            $page = $website->serve($request, $home['site'], '', AppPath::base().'/'.ServeMarketingByHost::IN_APP);
            $page->headers->set('Cache-Control', 'no-store');

            return $page;
        }
        // SHOW-5a: on a client's own address, that client's published website (it links to sign-in); without one, sign-in.
        if ($request->path() === '/' && ! Auth::guard('web')->check() && ($client = $host->client()) !== null && ($address = $clientSites->forClient($client)) !== null) {
            return redirect()->away($address)->header('Cache-Control', 'no-store');
        }
        $brand = $brands->for($host->partner(), $host->client());
        // A client's own address speaks its language (or its country's) until the person picks one.
        $locale = $locales->resolve(organization: $host->client());
        // Languages offered on this address, and the hash of its wording (LANG-1).
        $state = $localization->current();
        $directions = array_column($state['languages'], 'direction', 'code');

        return response()->view('app', [
            'brand' => $brand,
            'favicon' => AppPath::to($this->favicon($brand)),
            // The folder the app lives in on this host (SUBDIR-1), "" at the root.
            'base' => AppPath::base(),
            'locales' => $state['locales'],
            'languages' => $state['languages'],
            'i18n' => $state['i18n'],
            'defaultLocale' => $locale,
            'direction' => $directions[$locale] ?? LocaleResolver::direction($locale),
            'rtlLocales' => array_keys(array_filter($directions, fn (string $direction) => $direction === 'rtl')),
            // Which sign-up, sign-in and recovery options this address offers (no secrets).
            'signup' => $signup->options(),
            // The service worker keeps only this page for opening offline, never a website or a demo page.
        ])->header('X-App-Shell', '1');
    }

    /**
     * The brand's favicon or mark, or else a small SVG icon in the brand color
     * with the brand's first letter, so every partner gets its own tab icon.
     *
     * @param  array{name: string, primary_color: string, mark_url: string|null, favicon_url: string|null}  $brand
     */
    private function favicon(array $brand): string
    {
        if (($brand['favicon_url'] ?? null) !== null || $brand['mark_url'] !== null) {
            return $brand['favicon_url'] ?? $brand['mark_url'];
        }

        $hex = ltrim($brand['primary_color'], '#');
        [$r, $g, $b] = array_map(fn (string $part) => hexdec($part) / 255, str_split($hex, 2));
        $luminance = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        $text = $luminance > 0.6 ? '#111114' : '#FFFFFF';
        $letter = e(mb_strtoupper(mb_substr($brand['name'], 0, 1)));

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" rx="16" fill="#'.$hex.'"/>'
            .'<text x="32" y="43" font-family="Arial,sans-serif" font-size="32" font-weight="700" text-anchor="middle" fill="'.$text.'">'.$letter.'</text>'
            .'</svg>';

        return 'data:image/svg+xml,'.rawurlencode($svg);
    }
}
