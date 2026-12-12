<?php

namespace Modules\Procurement\Projects;

use App\Platform\Tenancy\Models\Organization;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Services\Procurements;
use Modules\Projects\Contracts\CostSource;

/**
 * Purchase orders "for a project" count as its actual cost from approval on
 * (committed: approved, sent, received or closed; never drafts, waiting,
 * rejected or cancelled ones), under the budget category "materials", in
 * the order's currency (Projects' CostSource contract, PJ-7).
 */
final class OrdersForProjects implements CostSource
{
    public const COMMITTED = ['approved', 'sent', 'partly_received', 'received', 'closed'];

    public function __construct(private Procurements $procurements) {}

    public function module(): string
    {
        return 'procurement';
    }

    public function costsFor(Organization $company, string $projectId): array
    {
        return $this->procurements->query(Order::class, $company)->where('project_id', $projectId)
            ->whereIn('status', self::COMMITTED)->orderBy('order_date')->limit(2000)->get()
            ->map(fn (Order $order) => [
                'category' => 'materials',
                'label' => __('procurement::procurement.project_cost_label'),
                'reference' => $order->number,
                'on' => $order->order_date->toDateString(),
                'amount_minor' => (int) $order->total_minor,
                'currency' => $order->currency_code,
            ])->values()->all();
    }
}
