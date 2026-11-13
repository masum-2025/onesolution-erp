<?php

namespace Modules\Education\Directory;

use App\Platform\Portal\Models\PortalLink;
use App\Platform\Portal\PortalAccess;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;

/**
 * Education's public service for portal pages of other modules: the student
 * a portal member reaches (B2B2C). Their own record (the "self" link) or,
 * with a record (link id), a child a guardian is linked to; only while the
 * student sits in a section. Null for anything else, so the caller answers
 * the same 404 and a portal member learns nothing about other students.
 */
class PortalStudents
{
    public function __construct(
        private CurrentContext $context,
        private PortalAccess $portal,
        private AcademicDirectory $academic,
    ) {}

    /**
     * @return array{company: Organization, student: array<string, mixed>, enrollment: array<string, mixed>, relation: string}|null
     */
    public function resolve(?string $record): ?array
    {
        if (! $this->portal->isPortal()) {
            return null;
        }
        $membership = $this->context->membership();
        $link = PortalLink::query()->where('membership_id', $membership->getKey())->where('organization_id', $membership->organization_id)
            ->where('subject_type', 'education.student')->where('status', PortalLink::ACTIVE)
            ->when($record === null, fn ($query) => $query->where('relation', 'self'), fn ($query) => $query->whereKey($record))
            ->first(['subject_id', 'relation']);
        if ($link === null) {
            return null;
        }
        $company = $this->academic->companyOf($this->context->organization());
        $student = $this->academic->student($company, $link->subject_id);
        $enrollment = $student === null ? null : $this->academic->enrollment($company, $student['id']);
        if ($student === null || ($enrollment['section_id'] ?? null) === null) {
            return null;
        }

        return ['company' => $company, 'student' => $student, 'enrollment' => $enrollment, 'relation' => (string) $link->relation];
    }
}
