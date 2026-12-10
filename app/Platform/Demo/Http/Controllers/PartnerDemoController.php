<?php

namespace App\Platform\Demo\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Demo\Exceptions\DemoException;
use App\Platform\Demo\Http\Requests\ChooseDemoRequest;
use App\Platform\Demo\Models\Demo;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Services\Websites;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Partners\Enums\DomainServes;
use App\Platform\Partners\Enums\DomainStatus;
use App\Platform\Partners\Http\Controllers\Concerns\PartnerConsole;
use App\Platform\Partners\Http\Requests\PartnerReasonRequest;
use App\Platform\Partners\Models\PartnerDomain;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;

/**
 * Partner console (SHOW-5f): a partner, white-label or reseller, makes its own clients
 * the live demos of its website. Everyone in the partner sees them; owners change them.
 */
class PartnerDemoController extends Controller
{
    use PartnerConsole;

    public function __construct(private Demos $demos, private SectorCatalog $sectors) {}

    public function index(): JsonResponse
    {
        $base = $this->base();

        return response()->json([
            'data' => $this->demos->of($this->partner())->map(fn (Demo $demo) => $this->present($demo, $base))->values(),
            // Without its own app address a partner's demos open nowhere (the platform's address opens the platform's).
            'app_address' => $base,
        ]);
    }

    public function store(ChooseDemoRequest $request): JsonResponse
    {
        $this->requireRole(PartnerUserRole::Owner);
        // Any other partner's organization is the same "not found".
        $client = Organization::query()->where('partner_id', $this->partner()->getKey())->whereKey($request->validated('organization_id'))->first()
            ?? throw DemoException::notFound();
        $demo = $this->demos->choose($this->partner(), $client, $request->user());

        return response()->json(['data' => $this->present($demo, $this->base()), 'message' => __('demo.messages.chosen')], 201);
    }

    public function destroy(PartnerReasonRequest $request, string $demo): JsonResponse
    {
        $this->requireRole(PartnerUserRole::Owner);
        $found = Demo::query()->with('organization')->where('partner_id', $this->partner()->getKey())->whereKey($demo)->where('is_active', true)->first()
            ?? throw DemoException::notFound();
        $this->demos->withdraw($found, $request->user(), $request->validated('reason'));

        return response()->json(['message' => __('demo.messages.withdrawn')]);
    }

    /** Where this partner's demos open: the platform's address for the house partner, else its own app address once proven. */
    private function base(): ?string
    {
        if ($this->partner()->is_house) {
            return rtrim((string) config('app.url'), '/');
        }
        $host = PartnerDomain::query()->where('partner_id', $this->partner()->getKey())->whereNull('organization_id')
            ->where('status', DomainStatus::Active)->where('serves', DomainServes::App)->orderBy('created_at')->value('host');

        return $host === null ? null : Websites::origin($host);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Demo $demo, ?string $base): array
    {
        return [
            'id' => $demo->getKey(),
            'product' => $demo->product,
            'product_name' => $demo->product === Demos::ALL ? __('demo.partner.all') : ($this->sectors->has($demo->product) ? $this->sectors->get($demo->product)->label() : $demo->product),
            'client' => ['id' => $demo->organization_id, 'name' => $demo->organization?->displayName()],
            'is_active' => $demo->is_active,
            'url' => $demo->is_active && $base !== null ? $base.'/demo/'.$demo->product : null,
        ];
    }
}
