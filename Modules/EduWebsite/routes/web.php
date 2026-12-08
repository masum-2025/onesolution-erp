<?php

use App\Platform\Sites\SiteResolver;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Modules\EduWebsite\Http\Controllers\ApplyController;
use Modules\EduWebsite\Http\Controllers\PublicSiteController;
use Modules\EduWebsite\Http\Middleware\SiteOnItsAddress;

/*
| A school's public website on the app's own host: "/s/{slug}/…" (for
| anyone; no session or cookie is started; limited per visitor in the
| controller). The same site at "{slug}.{sites domain}" is served by
| ServeSiteByHost.
*/

// The sites server asks before making a certificate for a host (on-demand TLS); "_" is never in a slug.
Route::get('s/_tls', [PublicSiteController::class, 'tls'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, AddQueuedCookiesToResponse::class])
    ->name('edu-website.tls');

// An admission enquiry from a published page's form (its own signed token; no session or cookie).
Route::post('s/{slug}/enquiry', [PublicSiteController::class, 'enquireByPath'])
    ->where('slug', SiteResolver::SLUG_PATTERN)
    ->middleware(['throttle:edu-website-enquiry', SiteOnItsAddress::class])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, AddQueuedCookiesToResponse::class])
    ->name('edu-website.enquiry');

// EDU-3a: an online application (with its files), its SMS code, and the status check (signed token or limits in the controller).
$noSession = [StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, AddQueuedCookiesToResponse::class];
Route::post('s/{slug}/apply/{step?}', [ApplyController::class, 'byPath'])
    ->where(['slug' => SiteResolver::SLUG_PATTERN, 'step' => 'confirm|status'])->middleware(['throttle:edu-website-apply', SiteOnItsAddress::class])->withoutMiddleware($noSession)->name('edu-website.apply');

Route::get('s/{slug}/{path?}', [PublicSiteController::class, 'byPath'])
    ->where('slug', SiteResolver::SLUG_PATTERN)
    ->where('path', '.*')
    ->middleware(SiteOnItsAddress::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, AddQueuedCookiesToResponse::class])
    ->name('edu-website.public');
