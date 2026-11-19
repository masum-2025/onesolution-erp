<?php

namespace Modules\Merchandising\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Http\Controllers\Concerns\FindsMerchandise;
use Modules\Merchandising\Http\MerchandisingPresenter;
use Modules\Merchandising\Http\Requests\TnaTaskRequest;
use Modules\Merchandising\Http\Requests\TnaTemplateRequest;
use Modules\Merchandising\Models\TnaPlan;
use Modules\Merchandising\Models\TnaTask;
use Modules\Merchandising\Models\TnaTemplate;
use Modules\Merchandising\Services\Inquiries;
use Modules\Merchandising\Services\Merchandise;
use Modules\Merchandising\Services\Quotations;
use Modules\Merchandising\Services\TnaPlans;
use Modules\Merchandising\Services\TnaTemplates;

/**
 * TNA templates and presets of the company (read: merchandising.view;
 * written: merchandising.manage at the company); milestones done or noted
 * (merchandising.tna or .manage at the order's unit); what is late or due
 * soon; and what the forms choose from.
 */
class TnaController extends Controller
{
    use FindsMerchandise;

    public function __construct(
        private Merchandise $merchandise,
        private TnaTemplates $templates,
        private TnaPlans $plans,
        private Quotations $quotations,
        private Organizations $buyers,
        private BuyerOrders $orders,
        private MerchandisingPresenter $presenter,
    ) {}

    public function templates(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);

        return response()->json(['data' => $this->templates->all($company)->map(fn (TnaTemplate $template) => $this->presenter->template($template, $this->templates->tasksOf($company, $template)))->values()]);
    }

    public function storeTemplate(TnaTemplateRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.manage', $company);
        $template = $this->templates->save($company, null, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->template($template, $this->templates->tasksOf($company, $template))], 201);
    }

    public function updateTemplate(TnaTemplateRequest $request, string $organization, string $template): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.manage', $company);
        $found = $this->merchandise->query(TnaTemplate::class, $company)->whereKey($template)->first() ?? throw MerchandisingException::notFound('template');
        $saved = $this->templates->save($company, $found, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->template($saved, $this->templates->tasksOf($company, $saved))]);
    }

    public function presets(string $organization): JsonResponse
    {
        [$unit] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);

        return response()->json(['data' => $this->templates->presets()]);
    }

    public function applyPreset(Request $request, string $organization, string $key): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.manage', $company);

        return response()->json(['data' => $this->templates->apply($company, $key, $request->user())]);
    }

    public function updateTask(TnaTaskRequest $request, string $organization, string $task): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->merchandise->query(TnaTask::class, $company)->whereKey($task)->first() ?? throw MerchandisingException::notFound('task');
        $plan = $this->recordIn(TnaPlan::class, $unit, $company, $found->plan_id, 'task');
        $at = $this->unitOf($plan->unit_id);
        $manages = Gate::allows('merchandising.manage', $at);
        if (! $manages) {
            Gate::authorize('merchandising.tna', $at);
        }
        $saved = $this->plans->updateTask($company, $found, (int) $request->validated('base_version'), $request->validated(), $manages, $request->user());
        $warning = (int) $this->merchandise->rule('tna_warning_days', $at);

        return response()->json(['data' => $this->presenter->task($saved, TnaPlans::state($saved, $this->merchandise->today($company), $warning),
            $this->presenter->people([$saved->owner_id]), true)]);
    }

    /** Milestones late or due soon of open orders here; "mine" = only those I own. */
    public function due(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);
        $mine = $request->boolean('mine');
        $warning = (int) $this->merchandise->rule('tna_warning_days', $unit);
        $rows = $this->plans->due($company, $this->unitIds($unit), $warning, $mine ? $request->user()->getKey() : null);
        $people = $this->presenter->people(array_map(fn (array $row) => $row['task']->owner_id, $rows));

        return response()->json(['data' => array_map(fn (array $row) => [
            ...$this->presenter->task($row['task'], $row['state'], $people),
            'factory_order_id' => $row['plan']->factory_order_id, 'ship_on' => $row['plan']->ship_on->toDateString(),
        ], $rows), 'meta' => ['warning_days' => $warning]]);
    }

    /** Buyers, delivery terms, TNA templates, the default currency and validity, for the forms. */
    public function lookups(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('merchandising.view', $unit);
        $query = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'buyer_id' => ['nullable', 'string', 'size:26']]);
        $people = OrganizationMembership::query()->whereIn('organization_id', $this->merchandise->subtreeIds($company))
            ->where('status', MembershipStatus::Active)->pluck('user_id')->unique()->all();

        return response()->json(['data' => [
            'buyers' => $this->buyers->search($company, Inquiries::BUYER_TAG, $query['q'] ?? null),
            // A buyer's styles, when one is asked about.
            'styles' => empty($query['buyer_id']) ? [] : $this->orders->styles($company, $query['buyer_id']),
            'people' => User::query()->whereKey($people)->orderBy('name')->get(['id', 'name'])->map(fn (User $user) => ['id' => $user->getKey(), 'name' => $user->name])->values(),
            'today' => $this->merchandise->today($company)->toDateString(),
            'incoterms' => $this->quotations->incoterms($unit),
            'currency_code' => $this->merchandise->currency($company),
            'quote_validity_days' => (int) $this->merchandise->rule('quote_validity_days', $unit),
            'quote_approval' => $this->merchandise->rule('quote_approval', $unit) === true,
            'amendment_approval' => $this->merchandise->rule('amendment_approval', $unit) === true,
            'tna_templates' => $this->templates->all($company)->where('is_active', true)->map(fn (TnaTemplate $template) => $this->presenter->template($template))->values(),
            'default_tna_template' => $this->merchandise->rule('default_tna_template', $unit),
        ]]);
    }
}
