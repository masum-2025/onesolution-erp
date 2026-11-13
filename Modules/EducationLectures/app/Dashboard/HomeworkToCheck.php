<?php

namespace Modules\EducationLectures\Dashboard;

use App\Platform\Attention\AttentionItem;
use App\Platform\Attention\Contracts\AttentionProvider;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Support\Facades\Gate;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\Submission;
use Modules\EducationLectures\Services\Classroom;

/**
 * In the bell: answers waiting to be checked, on the homework a teacher
 * gave (or, for who manages lectures, any homework of the campus).
 */
final class HomeworkToCheck implements AttentionProvider
{
    public function items(CurrentContext $context): array
    {
        $place = LecturePlace::of($context);
        if ($place === null || ! Gate::allows('education_lectures.view', $place->unit)) {
            return [];
        }
        $classroom = app(Classroom::class);
        $manages = Gate::allows('education_lectures.manage', $place->unit);
        $homework = $classroom->query(Homework::class, $place->company)->whereIn('unit_id', $place->units)->whereIn('status', ['published', 'closed'])
            ->when(! $manages, fn ($query) => $query->where('posted_by', $context->user()->getKey()))->select('id');
        $waiting = $classroom->query(Submission::class, $place->company)->where('status', 'submitted')->whereIn('homework_id', $homework)->count();

        return $waiting === 0 ? [] : [new AttentionItem('education_lectures.to_check', __('education_lectures::dashboard.attention_to_check'), $waiting, '/homework?to_check=1', 'info')];
    }
}
