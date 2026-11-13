<?php

namespace Modules\EducationLectures\Services;

use App\Platform\Portal\Models\PortalLink;
use App\Platform\Portal\PortalAccess;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationLectures\Exceptions\LectureException;

/**
 * The student a portal member reaches (B2B2C): their own record (the
 * "self" link) or, with a record (link id), a child a guardian is linked
 * to; only while the student sits in a section. Anything else is the same
 * 404, so a portal member learns nothing about other students.
 */
class PortalStudents
{
    public function __construct(
        private CurrentContext $context,
        private PortalAccess $portal,
        private Classroom $classroom,
        private AcademicDirectory $academic,
    ) {}

    /**
     * @return array{company: Organization, student: array<string, mixed>, enrollment: array<string, mixed>, relation: string}
     */
    public function resolve(?string $record): array
    {
        if (! $this->portal->isPortal()) {
            throw LectureException::notFound('student');
        }
        $membership = $this->context->membership();
        $link = PortalLink::query()->where('membership_id', $membership->getKey())->where('organization_id', $membership->organization_id)
            ->where('subject_type', 'education.student')->where('status', PortalLink::ACTIVE)
            ->when($record === null, fn ($query) => $query->where('relation', 'self'), fn ($query) => $query->whereKey($record))
            ->first(['subject_id', 'relation']);
        $company = $this->classroom->companyOf($this->context->organization());
        $student = $link === null ? null : $this->academic->student($company, $link->subject_id);
        $enrollment = $student === null ? null : $this->academic->enrollment($company, $student['id']);
        if ($student === null || ($enrollment['section_id'] ?? null) === null) {
            throw LectureException::notFound('student');
        }

        return ['company' => $company, 'student' => $student, 'enrollment' => $enrollment, 'relation' => (string) $link->relation];
    }

    /**
     * Only the student themselves (their "self" link) acts: submits homework,
     * joins a live class. A guardian reads.
     *
     * @return array{company: Organization, student: array<string, mixed>, enrollment: array<string, mixed>, relation: string}
     */
    public function self(): array
    {
        return $this->resolve(null);
    }
}
