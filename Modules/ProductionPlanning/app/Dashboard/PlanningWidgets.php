<?php

namespace Modules\ProductionPlanning\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Dashboard\Contracts\DashboardWidget;
use App\Platform\Dashboard\WidgetData;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\ProductionPlanning\Services\Board;
use Modules\ProductionPlanning\Services\Planner;

/**
 * Production planning on the dashboard and in the bell, for the unit in the
 * context and the units below it: draft and firm plans ending after their
 * order's ship date (late) or within the buffer days before it (tight).
 * Shown, never sent, so it stops with the module.
 */
final class PlanningWidgets implements AttentionProvider, DashboardWidget
{
    public function data(CurrentContext $context): array
    {
        [, $company, $units] = self::scope($context);
        $rows = $company === null ? [] : app(Board::class)->late($company, $units);
        $late = count(array_filter($rows, fn (array $row) => $row['state'] === 'late'));

        return WidgetData::stat($late, hint: __('production_planning::dashboard.late_plans_hint', ['tight' => count($rows) - $late]));
    }

    public function items(CurrentContext $context): array
    {
        [$unit, $company, $units] = self::scope($context);
        if ($company === null || ! Gate::allows('production_planning.view', $unit)) {
            return [];
        }
        $late = count(app(Board::class)->late($company, $units, false));

        return $late > 0
            ? [new AttentionItem('production_planning.late', __('production_planning::dashboard.attention_late'), $late, '/production-planning/plans?late=1', 'warn')]
            : [];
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
        $planner = app(Planner::class);

        return [$unit, $planner->companyOf($unit), $planner->subtreeIds($unit)];
    }
}
