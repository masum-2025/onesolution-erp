<?php

namespace Modules\OnlineExam\Listeners;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Modules\Education\Directory\AcademicDirectory;
use Modules\OnlineExam\Events\ResultReady;
use Modules\OnlineExam\Events\TestPublished;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Models\TestSection;
use Modules\OnlineExam\Services\Place;

/**
 * Mails families with a login, each in their language: a test published
 * for the section (rule online_exam.notify_published), and a try's score
 * (to the student; to guardians too by rule online_exam.results_to_guardians).
 * Nothing is sent while the module is off.
 */
class TellOnlineExam implements ShouldQueue
{
    public function __construct(
        private Place $place,
        private AcademicDirectory $academic,
        private Notifier $notifier,
        private ModuleResolver $modules,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function published(TestPublished $event): void
    {
        $company = $this->company($event->companyId);
        $test = $company === null ? null : $this->place->query(OnlineTest::class, $company)->whereKey($event->testId)->where('status', 'published')->first();
        if ($test === null || ! $this->rule($test->unit_id, 'online_exam.notify_published')) {
            return;
        }
        $students = [];
        foreach ($this->place->query(TestSection::class, $company)->where('test_id', $test->getKey())->pluck('section_id') as $sectionId) {
            $students = [...$students, ...array_column($this->academic->sectionStudents($company, $sectionId), 'id')];
        }
        $users = $this->users($company, $students, true);
        $timezone = $this->place->timezone($company);
        if ($users->isNotEmpty()) {
            $this->notifier->notify('online_exam.published', $users, fn (string $locale) => [
                'organization' => $company->displayName($locale),
                'subject' => $this->subject($company, $test->subject_id, $locale),
                'title' => $test->title,
                'opens' => $test->opens_at->setTimezone($timezone)->locale($locale)->translatedFormat('j F Y, g:i A'),
                'closes' => $test->closes_at->setTimezone($timezone)->locale($locale)->translatedFormat('j F Y, g:i A'),
            ], $company->partner, $company);
        }
    }

    public function resultReady(ResultReady $event): void
    {
        $company = $this->company($event->companyId);
        $attempt = $company === null ? null : $this->place->query(Attempt::class, $company)->whereKey($event->attemptId)->where('status', 'marked')->first();
        $test = $attempt === null ? null : $this->place->query(OnlineTest::class, $company)->whereKey($attempt->test_id)->first();
        if ($test === null) {
            return;
        }
        $users = $this->users($company, [$attempt->student_id], $this->rule($test->unit_id, 'online_exam.results_to_guardians'));
        $student = $this->academic->student($company, $attempt->student_id);
        if ($users->isNotEmpty()) {
            $this->notifier->notify('online_exam.result_ready', $users, fn (string $locale) => [
                'organization' => $company->displayName($locale),
                'student' => (string) ($student['name'] ?? ''),
                'subject' => $this->subject($company, $test->subject_id, $locale),
                'title' => $test->title,
                'score' => rtrim(rtrim(number_format($attempt->score_centi / 100, 2), '0'), '.').'/'.rtrim(rtrim(number_format($attempt->full_centi / 100, 2), '0'), '.'),
            ], $company->partner, $company);
        }
    }

    /**
     * The students' own logins and, with families, their guardians' and portal links'.
     *
     * @param  list<string>  $studentIds
     * @return Collection<int, User>
     */
    private function users(Organization $company, array $studentIds, bool $families): Collection
    {
        if ($studentIds === []) {
            return new Collection;
        }
        $userIds = array_filter(array_column($this->academic->students($company, $studentIds), 'user_id'));
        if ($families) {
            foreach ($this->academic->noticeContacts($company, $studentIds) as $contacts) {
                $userIds = [...$userIds, ...array_filter(array_column($contacts, 'user_id'))];
            }
        }
        $userIds = [...$userIds, ...PortalLink::query()->where('organization_id', $company->getKey())->where('subject_type', 'education.student')
            ->whereIn('subject_id', $studentIds)->where('status', PortalLink::ACTIVE)->when(! $families, fn ($query) => $query->where('relation', 'self'))
            ->pluck('user_id')->filter()->all()];

        return User::query()->whereKey(array_values(array_unique($userIds)))->get();
    }

    private function subject(Organization $company, string $subjectId, string $locale): string
    {
        $subject = $this->academic->subjects($company, [$subjectId])[$subjectId] ?? null;

        return $subject === null ? '' : (string) ($subject['name'][$locale] ?? $subject['name']['en'] ?? (reset($subject['name']) ?: ''));
    }

    private function company(string $id): ?Organization
    {
        $company = Organization::query()->find($id);

        return $company !== null && $this->modules->isEnabled('online_exam', $company) ? $company : null;
    }

    private function rule(string $unitId, string $rule): bool
    {
        $unit = Organization::query()->find($unitId);

        return $unit !== null && (bool) $this->rules->get($rule, $this->contexts->forOrganization($unit));
    }
}
