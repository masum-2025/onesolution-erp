<?php

namespace App\Platform\Demo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Demo\Http\Requests\EnterDemoRequest;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\DemoPeople;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Services\SectorSwitches;
use App\Platform\Partners\HostContext;
use App\Platform\Sites\OrganizationWebsites;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * "/demo/{product}" for anyone: a page that offers the demo company's website
 * (when a module gives it one) and the read-only demo software (SHOW-5a).
 * Only the house partner makes demos; they open on the platform's address and on every
 * partner's own app address, in that partner's brand (SHOW-5f); never on a client's address.
 */
class DemoController extends Controller
{
    public function __construct(private Demos $demos, private SectorSwitches $switches, private OrganizationWebsites $websites, private DemoPeople $people) {}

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
            'others' => $this->demos->besides($demo)->filter(fn (Demo $other) => $this->switches->demoOpen($host->partner() ?? $demo->partner, $other->organization->sector_key ?? $other->product))->values(),
            'whole' => $demo->product === Demos::ALL,
            // SHOW-5h: whom else it can be seen as, one per role.
            'people' => $people = $this->people->of($demo),
            'atOnce' => $this->people->atOnce($people),
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    /** The software page's address before SHOW-5a. */
    public function app(string $product): RedirectResponse
    {
        return redirect()->to(url('/demo/'.$product));
    }

    public function enter(EnterDemoRequest $request, HostContext $host, string $product): RedirectResponse|Response
    {
        $demo = $this->demoOn($host, $product);
        if ($demo === null) {
            return $this->missing();
        }
        // Only someone on this demo's own list, never anyone else.
        $chosen = $request->validated('person');
        $person = $chosen === null ? null : $this->people->find($demo, $chosen);
        if ($chosen !== null && $person === null) {
            return $this->missing();
        }
        $this->demos->enter($request, $demo, $person);

        return redirect()->to(url('/'));
    }

    private function demoOn(HostContext $host, string $product): ?Demo
    {
        $house = Partner::query()->where('is_house', true)->first();
        $demo = $house === null || $host->clientRootId() !== null ? null : $this->demos->find($product, $house);

        // SHOW-1: closed while this address's website (the partner's, else the platform's) has its demos, or this demo's sector, off.
        return $demo !== null && $this->switches->demoOpen($host->partner() ?? $house, $demo->organization->sector_key ?? $demo->product) ? $demo : null;
    }

    private function missing(): Response
    {
        return response()->view('demo.missing', [], 404)->header('Cache-Control', 'no-store');
    }
}
