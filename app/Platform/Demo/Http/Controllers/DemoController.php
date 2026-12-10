<?php

namespace App\Platform\Demo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Services\SectorSwitches;
use App\Platform\Partners\HostContext;
use App\Platform\Sites\OrganizationWebsites;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "/demo/{product}" for anyone: a page that offers the demo company's website
 * (when a module gives it one) and the read-only demo software (SHOW-5a).
 * Each address opens its own partner's demos (SHOW-5f): the platform's address the
 * house partner's, a partner's address that partner's; a client's own address none.
 */
class DemoController extends Controller
{
    public function __construct(private Demos $demos, private SectorSwitches $switches, private OrganizationWebsites $websites) {}

    public function show(HostContext $host, string $product): Response
    {
        $demo = $this->demoOn($host, $product);
        if ($demo === null) {
            return $this->missing();
        }

        // The login button is a form post, so nobody is signed in by a link alone.
        return response()->view('demo.enter', [
            'demo' => $demo,
            'name' => $demo->organization->displayName(),
            'website' => $this->websites->of($demo->organization),
            // A demo whose sector the website has off is not offered (SHOW-1), from "all" (SHOW-5e-2) or beside its own.
            'others' => $this->demos->besides($demo)->filter(fn (Demo $other) => $this->switches->demoOpen($demo->partner, $other->organization->sector_key ?? $other->product))->values(),
            'whole' => $demo->product === Demos::ALL,
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    /** The software page's address before SHOW-5a. */
    public function app(string $product): RedirectResponse
    {
        return redirect()->to(url('/demo/'.$product));
    }

    public function enter(Request $request, HostContext $host, string $product): RedirectResponse|Response
    {
        $demo = $this->demoOn($host, $product);
        if ($demo === null) {
            return $this->missing();
        }
        $this->demos->enter($request, $demo);

        return redirect()->to(url('/'));
    }

    private function demoOn(HostContext $host, string $product): ?Demo
    {
        $partner = $host->isPlatform() ? Partner::query()->where('is_house', true)->first() : ($host->clientRootId() === null ? $host->partner() : null);
        $demo = $partner === null ? null : $this->demos->find($product, $partner);

        // SHOW-1: closed while the partner's website has its demos, or this demo's sector, off.
        return $demo !== null && $this->switches->demoOpen($partner, $demo->organization->sector_key ?? $demo->product) ? $demo : null;
    }

    private function missing(): Response
    {
        return response()->view('demo.missing', [], 404)->header('Cache-Control', 'no-store');
    }
}
