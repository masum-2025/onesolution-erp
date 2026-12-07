<?php

namespace App\Platform\Demo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Services\SectorSwitches;
use App\Platform\Partners\HostContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "/demo/{product}" for anyone: the demo company's website first (when a module
 * gives it one), else a page with one button into the read-only demo software.
 * Only on the platform's own address: a partner's or client's address never
 * opens the platform's demo companies.
 */
class DemoController extends Controller
{
    public function __construct(private Demos $demos, private SectorSwitches $switches) {}

    public function show(HostContext $host, string $product): Response
    {
        $demo = $this->demoOn($host, $product);
        if ($demo === null) {
            return $this->missing();
        }
        if (($website = $this->demos->website($demo)) !== null) {
            return redirect()->away($website);
        }

        return redirect()->to(url('/demo/'.$demo->product.'/app'));
    }

    /** The page with the button (a form post, so nobody is signed in by a link alone). */
    public function app(HostContext $host, string $product): Response
    {
        $demo = $this->demoOn($host, $product);
        if ($demo === null) {
            return $this->missing();
        }

        return response()->view('demo.enter', [
            'demo' => $demo,
            'name' => $demo->organization->displayName(),
            'website' => $this->demos->website($demo),
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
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
        $demo = $host->isPlatform() ? $this->demos->find($product) : null;

        // SHOW-1: closed while the platform's website has its demos, or this demo's sector, off.
        return $demo !== null && $this->switches->demoOpen($demo->organization->sector_key ?? $demo->product) ? $demo : null;
    }

    private function missing(): Response
    {
        return response()->view('demo.missing', [], 404)->header('Cache-Control', 'no-store');
    }
}
