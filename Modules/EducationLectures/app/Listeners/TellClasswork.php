<?php

namespace Modules\EducationLectures\Listeners;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\EducationLectures\Events\HomeworkChecked;
use Modules\EducationLectures\Events\HomeworkGiven;
use Modules\EducationLectures\Events\LiveClassScheduled;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\LiveClass;
use Modules\EducationLectures\Models\Submission;
use Modules\EducationLectures\Services\Classroom;
use Modules\EducationLectures\Services\Families;

/**
 * Mails families with a login about classwork, each in their language:
 * new homework and its check (rule education_lectures.notify_homework), a
 * new live class (rule education_lectures.notify_live_classes). Nothing is
 * sent while the module is off.
 */
class TellClasswork implements ShouldQueue
{
    public function __construct(
        private Classroom $classroom,
        private Families $families,
        private Notifier $notifier,
        private ModuleResolver $modules,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function homeworkGiven(HomeworkGiven $event): void
    {
        $company = $this->company($event->companyId);
        $homework = $company === null ? null : $this->classroom->query(Homework::class, $company)->whereKey($event->homeworkId)->where('status', 'published')->first();
        if ($homework === null || ! $this->allowed($homework->unit_id, 'education_lectures.notify_homework')) {
            return;
        }
        $users = $this->families->ofSection($company, $homework->section_id);
        if ($users->isNotEmpty()) {
            $this->notifier->notify('education_lectures.homework_given', $users, fn (string $locale) => [
                'organization' => $company->displayName($locale),
                'subject' => $this->families->subjectName($company, $homework->subject_id, $locale),
                'title' => $homework->title,
                'due' => $homework->due_on->locale($locale)->translatedFormat('j F Y'),
            ], $company->partner, $company);
        }
    }

    public function homeworkChecked(HomeworkChecked $event): void
    {
        $company = $this->company($event->companyId);
        $submission = $company === null ? null : $this->classroom->query(Submission::class, $company)->whereKey($event->submissionId)->first();
        $homework = $submission === null ? null : $this->classroom->query(Homework::class, $company)->whereKey($submission->homework_id)->first();
        if ($homework === null || ! $this->allowed($homework->unit_id, 'education_lectures.notify_homework')) {
            return;
        }
        $users = $this->families->users($company, [$submission->student_id]);
        if ($users->isNotEmpty()) {
            $this->notifier->notify($submission->status === 'redo' ? 'education_lectures.homework_redo' : 'education_lectures.homework_checked', $users, fn (string $locale) => [
                'organization' => $company->displayName($locale),
                'subject' => $this->families->subjectName($company, $homework->subject_id, $locale),
                'title' => $homework->title,
                'marks' => $submission->marks === null ? '—' : "{$submission->marks}/{$homework->full_marks}",
            ], $company->partner, $company);
        }
    }

    public function liveClassScheduled(LiveClassScheduled $event): void
    {
        $company = $this->company($event->companyId);
        $class = $company === null ? null : $this->classroom->query(LiveClass::class, $company)->whereKey($event->liveClassId)->where('status', 'scheduled')->first();
        if ($class === null || ! $this->allowed($class->unit_id, 'education_lectures.notify_live_classes')) {
            return;
        }
        $users = $this->families->ofSection($company, $class->section_id);
        $timezone = $this->classroom->timezone($company);
        if ($users->isNotEmpty()) {
            $this->notifier->notify('education_lectures.live_class_scheduled', $users, fn (string $locale) => [
                'organization' => $company->displayName($locale),
                'subject' => $this->families->subjectName($company, $class->subject_id, $locale),
                'title' => $class->title,
                'starts' => $class->starts_at->setTimezone($timezone)->locale($locale)->translatedFormat('j F Y, g:i A'),
            ], $company->partner, $company);
        }
    }

    private function company(string $id): ?Organization
    {
        $company = Organization::query()->find($id);

        return $company !== null && $this->modules->isEnabled('education_lectures', $company) ? $company : null;
    }

    private function allowed(string $unitId, string $rule): bool
    {
        $unit = Organization::query()->find($unitId);

        return $unit !== null && (bool) $this->rules->get($rule, $this->contexts->forOrganization($unit));
    }
}
