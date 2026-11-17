<?php

namespace Modules\LessonPlans\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Models\Progress;
use Modules\LessonPlans\Services\Place;
use Modules\LessonPlans\Services\Plans;
use Modules\LessonPlans\Services\Teaching;

/**
 * In the bell: how many section-and-subject plans have a topic behind
 * (not taught lesson_plans.behind_days after its planned end). Who manages
 * sees the campus; a teacher, the sections and subjects they teach.
 */
final class BehindSchedule implements AttentionProvider
{
    public function items(CurrentContext $context): array
    {
        $unit = $context->organization();
        $user = $context->user();
        if ($user === null || $unit->type === OrganizationType::Group || $unit->type === OrganizationType::Department || ! Gate::allows('lesson_plans.view', $unit)) {
            return [];
        }
        $place = app(Place::class);
        $teaching = app(Teaching::class);
        $company = $place->companyOf($unit);
        $manages = $teaching->manages($unit, $user);
        $taught = $manages ? null : ($teaching->taught($company, $unit, $user) ?? []);
        if ($taught === []) {
            return [];
        }
        $rows = $place->query(Progress::class, $company)->whereNull('done_on')->whereNotNull('planned_end')
            ->where('planned_end', '<', app(Plans::class)->behindBefore($company, $unit)->toDateString())
            ->when($taught !== null, fn ($query) => $query->whereIn('section_id', array_keys($taught)))
            ->get(['section_id', 'subject_id'])
            ->when($taught !== null, fn ($all) => $all->filter(fn (Progress $row) => in_array($row->subject_id, $taught[$row->section_id]['subjects'] ?? [], true)))
            ->unique(fn (Progress $row) => $row->section_id.'|'.$row->subject_id);
        if ($manages && $rows->isNotEmpty()) {
            // Only sections of this campus (one lookup per section).
            $units = $place->subtreeIds($unit);
            $academic = app(AcademicDirectory::class);
            $here = $rows->pluck('section_id')->unique()->filter(fn (string $id) => in_array($academic->section($company, $id)['unit_id'] ?? null, $units, true))->all();
            $rows = $rows->whereIn('section_id', $here);
        }

        return $rows->isEmpty() ? [] : [new AttentionItem('lesson_plans.behind', __('lesson_plans::dashboard.attention_behind'), $rows->count(), '/lesson-plans/progress?behind=1', 'warning')];
    }
}
