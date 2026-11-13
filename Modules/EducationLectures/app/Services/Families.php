<?php

namespace Modules\EducationLectures\Services;

use App\Models\User;
use App\Platform\Portal\Models\PortalLink;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Collection;
use Modules\Education\Directory\AcademicDirectory;

/**
 * The logins to tell about a student's classwork: the student, their
 * guardians with a login, and whoever the portal links to them. People
 * without a login are not told (mail only: nobody pays for a message a
 * day per section).
 */
class Families
{
    public function __construct(private AcademicDirectory $academic) {}

    /**
     * @param  list<string>  $studentIds
     * @return Collection<int, User>
     */
    public function users(Organization $company, array $studentIds): Collection
    {
        if ($studentIds === []) {
            return new Collection;
        }
        $userIds = array_filter(array_column($this->academic->students($company, $studentIds), 'user_id'));
        foreach ($this->academic->noticeContacts($company, $studentIds) as $contacts) {
            $userIds = [...$userIds, ...array_filter(array_column($contacts, 'user_id'))];
        }
        $userIds = [...$userIds, ...PortalLink::query()->where('organization_id', $company->getKey())->where('subject_type', 'education.student')
            ->whereIn('subject_id', $studentIds)->where('status', PortalLink::ACTIVE)->pluck('user_id')->filter()->all()];

        return User::query()->whereKey(array_values(array_unique($userIds)))->get();
    }

    /**
     * @return Collection<int, User>
     */
    public function ofSection(Organization $company, string $sectionId): Collection
    {
        return $this->users($company, array_column($this->academic->sectionStudents($company, $sectionId), 'id'));
    }

    /** A subject's name in a language (its own words, else English, else the first it has). */
    public function subjectName(Organization $company, string $subjectId, string $locale): string
    {
        $subject = $this->academic->subjects($company, [$subjectId])[$subjectId] ?? null;

        return $subject === null ? '' : (string) ($subject['name'][$locale] ?? $subject['name']['en'] ?? (reset($subject['name']) ?: ''));
    }
}
