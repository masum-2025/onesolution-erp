<?php

namespace Modules\Procurement\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Dashboard\Contracts\DashboardWidget;
use App\Platform\Dashboard\WidgetData;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Services\Procurements;

/**
 * Purchasing on the dashboard and in the bell, for the unit in the context
 * and the units below it: purchase orders past their expected date with
 * goods still to come (the late-order reminder: shown, never sent, so it
 * stops with the module), and requisitions and orders waiting for this
 * approver (never their own).
 */
final class ProcurementWidgets implements AttentionProvider, DashboardWidget
{
    /** Late purchase orders here. */
    public function data(CurrentContext $context): array
    {
        [, $company, $units] = self::scope($context);

        return WidgetData::stat($company === null ? 0 : self::lateCount($company, $units), hint: __('procurement::dashboard.late_hint'));
    }

    public function items(CurrentContext $context): array
    {
        [$unit, $company, $units] = self::scope($context);
        if ($company === null || ! Gate::allows('procurement.view', $unit)) {
            return [];
        }
        $items = [];
        $late = self::lateCount($company, $units);
        if ($late > 0) {
            $items[] = new AttentionItem('procurement.late', __('procurement::dashboard.attention_late'), $late, '/procurement', 'warn');
        }
        if (Gate::allows('procurement.approve', $unit)) {
            $procurements = app(Procurements::class);
            $me = $context->user()?->getKey();
            $requisitions = $procurements->query(Requisition::class, $company)->whereIn('unit_id', $units)->where('status', 'submitted')
                ->where(fn ($query) => $query->whereNull('requested_by')->orWhere('requested_by', '!=', $me))->count();
            if ($requisitions > 0) {
                $items[] = new AttentionItem('procurement.requisitions_waiting', __('procurement::dashboard.attention_requisitions'), $requisitions, '/procurement/requisitions?status=submitted', 'warn');
            }
            $orders = $procurements->query(Order::class, $company)->whereIn('unit_id', $units)->where('status', 'submitted')
                ->where(fn ($query) => $query->whereNull('created_by')->orWhere('created_by', '!=', $me))
                ->where(fn ($query) => $query->whereNull('submitted_by')->orWhere('submitted_by', '!=', $me))->count();
            if ($orders > 0) {
                $items[] = new AttentionItem('procurement.orders_waiting', __('procurement::dashboard.attention_orders'), $orders, '/procurement/orders?status=submitted', 'warn');
            }
        }

        return $items;
    }

    /** @param  list<string>  $units */
    public static function lateCount(Organization $company, array $units): int
    {
        $procurements = app(Procurements::class);

        return $procurements->query(Order::class, $company)->whereIn('unit_id', $units)->whereIn('status', Order::RECEIVABLE)
            ->whereNotNull('expected_date')->where('expected_date', '<', $procurements->today($company)->toDateString())->count();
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
        $procurements = app(Procurements::class);

        return [$unit, $procurements->companyOf($unit), $procurements->subtreeIds($unit)];
    }
}
