<?php

namespace Modules\Merchandising\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Dashboard\Contracts\DashboardWidget;
use App\Platform\Dashboard\WidgetData;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\Merchandising\Models\Amendment;
use Modules\Merchandising\Models\Quotation;
use Modules\Merchandising\Services\Merchandise;
use Modules\Merchandising\Services\TnaPlans;

/**
 * Merchandising on the dashboard and in the bell, for the unit in the
 * context and the units below it: TNA milestones of open orders past their
 * date (the TNA reminder: shown, never sent, so it stops with the module),
 * the ones I own that are due soon, and quotations and amendments waiting
 * for this approver (never their own).
 */
final class MerchandisingWidgets implements AttentionProvider, DashboardWidget
{
    /** Late TNA milestones here. */
    public function data(CurrentContext $context): array
    {
        [$unit, $company, $units] = self::scope($context);
        $late = $company === null ? 0 : self::count($company, $unit, $units, 'late');

        return WidgetData::stat($late, hint: __('merchandising::dashboard.tna_late_hint'));
    }

    public function items(CurrentContext $context): array
    {
        [$unit, $company, $units] = self::scope($context);
        if ($company === null || ! Gate::allows('merchandising.view', $unit)) {
            return [];
        }
        $items = [];
        $late = self::count($company, $unit, $units, 'late');
        if ($late > 0) {
            $items[] = new AttentionItem('merchandising.tna_late', __('merchandising::dashboard.attention_late'), $late, '/merchandising/tna', 'warn');
        }
        $me = $context->user()?->getKey();
        if ($me !== null) {
            $mine = self::count($company, $unit, $units, 'due', $me);
            if ($mine > 0) {
                $items[] = new AttentionItem('merchandising.tna_mine', __('merchandising::dashboard.attention_mine'), $mine, '/merchandising/tna?mine=1', 'info');
            }
        }
        if (Gate::allows('merchandising.approve', $unit)) {
            $merchandise = app(Merchandise::class);
            $quotations = $merchandise->query(Quotation::class, $company)->whereIn('unit_id', $units)->where('status', 'submitted')
                ->where(fn ($query) => $query->whereNull('created_by')->orWhere('created_by', '!=', $me))->count();
            if ($quotations > 0) {
                $items[] = new AttentionItem('merchandising.quotations_waiting', __('merchandising::dashboard.attention_quotations'), $quotations, '/merchandising/inquiries?status=quoted', 'warn');
            }
            $amendments = $merchandise->query(Amendment::class, $company)->whereIn('unit_id', $units)->where('status', 'pending')
                ->where(fn ($query) => $query->whereNull('requested_by')->orWhere('requested_by', '!=', $me))->count();
            if ($amendments > 0) {
                $items[] = new AttentionItem('merchandising.amendments_waiting', __('merchandising::dashboard.attention_amendments'), $amendments, '/merchandising/orders', 'warn');
            }
        }

        return $items;
    }

    /**
     * Milestones in a state (late, or due = late or due soon) of open orders here.
     *
     * @param  list<string>  $units
     */
    private static function count(Organization $company, Organization $unit, array $units, string $state, ?string $ownerId = null): int
    {
        $merchandise = app(Merchandise::class);
        $warning = $state === 'late' ? 0 : (int) $merchandise->rule('tna_warning_days', $unit);
        $rows = app(TnaPlans::class)->due($company, $units, $warning, $ownerId);

        return count(array_filter($rows, fn (array $row) => $state === 'due' || $row['state'] === 'late'));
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
        $merchandise = app(Merchandise::class);

        return [$unit, $merchandise->companyOf($unit), $merchandise->subtreeIds($unit)];
    }
}
