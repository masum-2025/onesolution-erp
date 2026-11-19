<?php

namespace Modules\ProductDev\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Dashboard\Contracts\DashboardWidget;
use App\Platform\Dashboard\WidgetData;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\ProductDev\Models\CostSheet;
use Modules\ProductDev\Services\Samples;
use Modules\ProductDev\Services\Workshop;

/**
 * Product development on the dashboard and in the bell, for the unit in the
 * context and the units below it: samples to make or send that are late or
 * due this week (the sample reminder: shown, never sent, so it stops with
 * the module), mine among them, and cost sheets waiting for this approver
 * (never their own).
 */
final class ProductDevWidgets implements AttentionProvider, DashboardWidget
{
    /** The widget's window: due within a week. */
    private const WEEK = 7;

    /** Samples late or due within a week here. */
    public function data(CurrentContext $context): array
    {
        [, $company, $units] = self::scope($context);
        $due = $company === null ? [] : app(Samples::class)->due($company, $units, self::WEEK);
        $late = count(array_filter($due, fn (array $row) => $row['state'] === 'late'));

        return WidgetData::stat(count($due), hint: __('product_dev::dashboard.samples_due_hint', ['late' => $late]));
    }

    public function items(CurrentContext $context): array
    {
        [$unit, $company, $units] = self::scope($context);
        if ($company === null || ! Gate::allows('product_dev.view', $unit)) {
            return [];
        }
        $samples = app(Samples::class);
        $items = [];
        $late = count(array_filter($samples->due($company, $units, 0), fn (array $row) => $row['state'] === 'late'));
        if ($late > 0) {
            $items[] = new AttentionItem('product_dev.samples_late', __('product_dev::dashboard.attention_late'), $late, '/product-dev/samples?due=1', 'warn');
        }
        $me = $context->user()?->getKey();
        if ($me !== null) {
            $mine = count($samples->due($company, $units, self::WEEK, $me));
            if ($mine > 0) {
                $items[] = new AttentionItem('product_dev.samples_mine', __('product_dev::dashboard.attention_mine'), $mine, '/product-dev/samples?mine=1', 'info');
            }
        }
        if (Gate::allows('product_dev.approve', $unit)) {
            $waiting = app(Workshop::class)->query(CostSheet::class, $company)->whereIn('unit_id', $units)->where('status', 'submitted')
                ->where(fn ($query) => $query->whereNull('created_by')->orWhere('created_by', '!=', $me))->count();
            if ($waiting > 0) {
                $items[] = new AttentionItem('product_dev.cost_sheets_waiting', __('product_dev::dashboard.attention_cost_sheets'), $waiting, '/product-dev/cost-sheets?status=submitted', 'warn');
            }
        }

        return $items;
    }

    /**
     * @return array{0: Organization, 1: Organization|null, 2: list<string>}
     */
    public static function scope(CurrentContext $context): array
    {
        $unit = $context->organization();
        if ($unit->type === OrganizationType::Group) {
            return [$unit, null, []];
        }
        $workshop = app(Workshop::class);

        return [$unit, $workshop->companyOf($unit), $workshop->subtreeIds($unit)];
    }
}
