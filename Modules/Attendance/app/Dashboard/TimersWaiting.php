<?php

namespace Modules\Attendance\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Dashboard\Contracts\DashboardWidget;
use App\Platform\Dashboard\WidgetData;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Services\Timers;
use Modules\Attendance\Services\Workplace;
use Modules\Hrm\Directory\EmployeeDirectory;

/**
 * Timers to look at (stopped by themselves, or a long break) at the unit and
 * below it: a count on the dashboard, and in the bell for people who review
 * them (not their own).
 */
final class TimersWaiting implements AttentionProvider, DashboardWidget
{
    public function data(CurrentContext $context): array
    {
        return WidgetData::stat($this->count($context), hint: __('attendance::dashboard.timers_hint'));
    }

    public function items(CurrentContext $context): array
    {
        if ($context->organization()->type === OrganizationType::Group || ! Gate::allows('attendance.correct', $context->organization())) {
            return [];
        }
        $count = $this->count($context, withoutOwn: true);

        return $count === 0 ? [] : [new AttentionItem('attendance.timers_waiting', __('attendance::dashboard.timers_attention'), $count, '/attendance/timers', 'warn')];
    }

    private function count(CurrentContext $context, bool $withoutOwn = false): int
    {
        $unit = $context->organization();
        if ($unit->type === OrganizationType::Group) {
            return 0;
        }
        $company = app(Workplace::class)->companyOf($unit);
        $own = $withoutOwn && $context->user() !== null ? app(EmployeeDirectory::class)->forUser($company, $context->user())?->id : null;

        return app(Timers::class)->waiting($company, $unit)->when($own, fn ($query) => $query->where('employee_id', '!=', $own))->count();
    }
}
