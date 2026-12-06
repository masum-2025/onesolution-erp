<?php

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

/*
 * Phase 8-2: every endpoint needs a signed-in person or an API key, except
 * the reviewed list below. A new public endpoint fails this test until it is
 * added here on purpose, with its protection noted.
 */

const REVIEWED_PUBLIC_ROUTES = [
    // Sign-in and the second step: throttled per address and account.
    'POST api/auth/login', 'POST api/auth/two-factor',
    'POST session/login', 'POST session/two-factor', 'POST session/passkey/options', 'POST session/passkey',
    // Invitations, sign-up and recovery: throttled, bot check, one-time codes.
    'GET session/invitations/{token}', 'POST session/invitations/{token}',
    'GET session/signup/options', 'GET session/legal/{kind}',
    'POST session/signup', 'POST session/recovery', 'POST session/signup/verify', 'POST session/recovery/verify', 'POST session/otp/resend',
    'GET session/portal/invitations/{key}', 'POST session/portal/signup', 'POST session/portal/signup/verify',
    // Public brand images and the app manifest for the address's brand.
    'GET brand-assets/{partner}/{kind}', 'GET client-brand-assets/{organization}/logo', 'GET company-logos/{organization}', 'GET manifest.webmanifest',
    // Signed, expiring download links. (Laravel's generic storage/{path} route is off, Phase 11.)
    'GET exports/{export}/download', 'GET audit-exports/{export}/download',
    // Module files (files/…): the HRM employee documents; class lecture files (signed, ten minutes).
    'GET files/hrm/{organization}/{document}',
    'GET files/lectures/{organization}/{file}',
    // An expense claim's receipt: signed, five minutes.
    'GET files/expenses/{organization}/{receipt}',
    // A certificate or report a provider sent with an audit result (Compliance): signed, ten minutes.
    'GET files/compliance/{organization}/results/{result}/{index}',
    // A job applicant's CV (Recruitment): signed, five minutes.
    'GET files/recruitment/{organization}/{file}',
    // A student's photo (Education): signed, five minutes.
    'GET files/education/{organization}/{student}/photo',
    // Images of document designs and the photo on an issued document (Education): signed, thirty minutes.
    'GET files/education/{organization}/assets/{asset}', 'GET files/education/{organization}/documents/{document}/photo',
    // A photo or paper sent with an online application (EDU-3a): signed, ten minutes, given only with education.admit.
    'GET files/education/{organization}/admission-files/{file}',
    // A library book cover or an e-book (EDU-8a): signed, sixty minutes, given only after library.view or the portal student's own class.
    'GET files/library/{organization}/{kind}/{id}',
    // A syllabus file (EDU-12a): signed, ten minutes, given only after lesson_plans.view.
    'GET files/lesson-plans/{organization}/{syllabus}',
    // A calendar event's picture (EDU-10a): signed, an hour, given only after calendar.view or the portal student's own class.
    'GET files/calendar/{organization}/{event}',
    // An asset's bill or photo (EDU-15a): signed, ten minutes, given only after fixed_assets.view.
    'GET files/fixed-assets/{organization}/{asset}',
    // A homework or answer file (EDU-5a): signed, ten minutes, given only after the person's access was checked.
    'GET files/homework/{organization}/{file}',
    // An online exam question's picture (EDU-13a): signed, short-lived, given only after access was checked.
    'GET files/online-exam/{organization}/{question}',
    // Signed, five minutes, given only after the module's own permission was checked: a dealer's papers, a collection's
    // deposit slip, L/C permits and export papers, files of a no-code app, tech pack files.
    'GET files/dealer-network/{organization}/{file}', 'GET files/dealer-sales/{organization}/{collection}',
    'GET files/factory/{organization}/permits/{permit}', 'GET files/factory/{organization}/export-docs/{item}',
    'GET files/nocode/{organization}/{file}', 'GET files/product-dev/{organization}/{file}',
    // The web installer (SUBDIR-1): a 404 once installed (EnsureInstallPending), throttled 30 a minute.
    'GET install', 'POST install',
    // Letter images: signed links only (Letters' Templates::assetLink).
    'GET files/letters/{organization}/assets/{asset}',
    // The QR check of an issued document (Education): throttled per address, one answer for every code that does
    // not verify, no private details.
    'GET api/public/education/verify/{organization}/{code}',
    // A lab report from its time-limited link (Diagnostics): random token kept only as a hash, throttled per
    // address, verified values only, expired 403 and every other miss the same 404.
    'GET api/public/diagnostics/reports/{organization}/{token}',
    // Gateway notices: signature checked and verified with the gateway; throttled.
    'POST payments/{gateway}/notify', 'GET payments/{gateway}/return/{outcome}', 'POST payments/{gateway}/return/{outcome}',
    // TLS certificate check for the web server: answers only for verified domains.
    'GET internal/tls/ask',
    // Health for monitoring tools: bearer token (404 without it), counts only, throttled.
    'GET internal/health',
    // Reworded texts for the browser (LANG-1): the current context's wording only (a signed-in
    // person's verified context, else the address's partner), plain texts, throttled.
    'GET api/i18n/{hash}/{locale}/{namespace?}',
    // An office bridge (zkteco-bridge.exe) for an app hosted online: its bearer token only (one
    // company, one bridge, revocable, only the SHA-256 kept), 120 calls a minute per token, 401
    // otherwise; its own company's devices given to it, nothing else.
    'GET api/zkteco/bridge/devices', 'POST api/zkteco/bridge/devices/{device}/readings', 'POST api/zkteco/bridge/devices/{device}/error',
    // A school's public website (WEB-1): published pages only (a draft only with a signed
    // preview link), GET only, no session or cookie, its own strict CSP, 120 a minute per address.
    'GET s/{slug}/{path?}',
    // A company website's drafts (MKT-1): only with a signed link from the console (an hour), GET only,
    // no session, noindex, its own strict CSP, 120 a minute per address; its stylesheet, script and fonts.
    'GET website-preview/{site}', 'GET website-preview/{site}/assets/{file}',
    // The public product demos (RELEASE-2): platform address only; entering is a form post with CSRF,
    // limited per address, audited, and signs in a read-only demo account (DemoReadOnly refuses writes).
    'GET demo/{product}', 'GET demo/{product}/app', 'POST demo/{product}/app',
    // The sites server asks whether a host may get a certificate (WEB-3a): yes for a site's address
    // or proven own domain, no for any other name; answers nothing else, 600 a minute per address.
    'GET s/_tls',
    // An admission enquiry from a published page (WEB-3b): its own signed token of the site, robots
    // dropped, five an hour per address and a few a day per number, details kept encrypted.
    'POST s/{slug}/enquiry',
    // Online admission (EDU-3a): the application with its files (the site's own signed token, robots dropped,
    // files checked by kind and size onto the private disk, ten an hour per address, a few per phone and round),
    // its SMS code (five tries, twenty an hour per address), and the status check (number + mobile, one answer
    // for every mismatch, thirty an hour per address). Only on published sites with Education on.
    'POST s/{slug}/apply/{step?}',
    // An online application's fee (EDU-3a): signed (company + application, two hours), no session, no scripts,
    // a strict CSP, the amount always the application's own fee still due; 20 a minute per address.
    'GET pay/admissions/{organization}/{admission}', 'POST pay/admissions/{organization}/{admission}',
    // A company's careers page (REC-1): open public jobs only, no session or cookie, no scripts and a
    // strict CSP, 60 pages a minute per address. Applying: the page's own signed token, robots dropped,
    // ten an hour per address and a few a day per email, CV kind and size checked, details encrypted,
    // nothing seen by the company until the email is confirmed (a POST from the mailed link's page).
    'GET careers/{slug}', 'GET careers/{slug}/jobs/{opening}', 'POST careers/{slug}/jobs/{opening}/apply',
    'GET careers/{slug}/confirm/{token}', 'POST careers/{slug}/confirm/{token}',
    // A job offer (REC-3): its own 48-character link (only the hash kept), read only until a POST answers it
    // once while it stands, no scripts, ten answers an hour per address.
    'GET careers/{slug}/offer/{token}', 'POST careers/{slug}/offer/{token}',
    // For search engines: a careers page's open jobs (what the page itself shows, same limits) and robots.txt (fixed text).
    'GET careers/{slug}/sitemap.xml', 'GET robots.txt',
    // Meta's callbacks (SC-1): only with Meta's signed_request (HMAC with the app secret), throttled.
    'POST api/meta/{app}/deauthorize', 'POST api/meta/{app}/data-deletion', 'GET api/meta/deletion/{code}',
    // Meta's webhook (SC-2): the verify token (GET) and X-Hub-Signature-256 (POST) are the proof, throttled.
    'GET api/meta/{app}/webhook', 'POST api/meta/{app}/webhook',
    // Coming back from Facebook's sign-in (SC-1): the one-time state (bound to person and company, 10 minutes) is the proof, throttled.
    'GET api/social/facebook/callback',
    // A post's photo (SC-1): only through a short-lived signed link.
    'GET files/social/{organization}/media/{media}',
    // An online order's payment link (SC-5a): signed (company + order, ends after online_orders.pay_link_hours),
    // no session, no scripts and a strict CSP, the amount always the order's own; 20 a minute per address.
    'GET pay/orders/{organization}/{order}', 'POST pay/orders/{organization}/{order}',
    // A courier's parcel notices (SC-5b): the account's own Bearer token (only its SHA-256 kept, compared in constant
    // time), one 401 for every unknown company, account or token, 404 when Online orders is off; 120 a minute per address.
    'POST api/couriers/{organization}/{courier}/webhook',
    // Health check, CSRF cookie, and the single page app shell.
    'GET up', 'GET sanctum/csrf-cookie', 'GET {path?}',
];

it('requires sign-in or an API key everywhere except the reviewed public endpoints', function () {
    $public = [];

    foreach (Route::getRoutes() as $route) {
        /** @var RouteDefinition $route */
        $guarded = collect($route->gatherMiddleware())->contains(
            fn ($middleware) => is_string($middleware) && (str_starts_with($middleware, 'auth') || $middleware === 'partner.key'),
        );

        if (! $guarded) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $public[] = "{$method} {$route->uri()}";
            }
        }
    }

    expect(array_values(array_diff($public, REVIEWED_PUBLIC_ROUTES)))->toBe([])
        // A reviewed entry that no longer exists is removed from the list too.
        ->and(array_values(array_diff(REVIEWED_PUBLIC_ROUTES, $public)))->toBe([]);
});

it('limits every public endpoint that takes input', function () {
    $unlimited = [];

    foreach (Route::getRoutes() as $route) {
        $middleware = $route->gatherMiddleware();
        $isPublicWrite = array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== []
            && in_array(collect($route->methods())->first().' '.$route->uri(), REVIEWED_PUBLIC_ROUTES, true);
        $limited = in_array('api', $middleware, true)
            || collect($middleware)->contains(fn ($name) => is_string($name) && str_starts_with($name, 'throttle'));

        if ($isPublicWrite && ! $limited) {
            $unlimited[] = $route->uri();
        }
    }

    expect($unlimited)->toBe([]);
});
