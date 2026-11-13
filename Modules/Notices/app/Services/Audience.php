<?php

namespace Modules\Notices\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Gate;
use Modules\Notices\Audiences\EducationAudience;
use Modules\Notices\Audiences\StaffAudience;
use Modules\Notices\Exceptions\NoticeException;

/**
 * Who a notice goes to, from its audience:
 *
 *   staff: {role_ids: [...]}  every staff member of the unit and below (or those holding the roles)
 *   people: [user ids]        chosen members of the unit and below
 *   education: {session_id, level_ids, section_ids, who: students|guardians|both}  where Education is on
 *
 * Staff, roles and chosen people need notices.send_all. Without it a sender
 * (a teacher) reaches only students and guardians of the sections Education
 * lets them see.
 */
class Audience
{
    public function __construct(private Place $place, private StaffAudience $staff, private EducationAudience $education) {}

    /**
     * Checks the audience is valid and the sender may reach it.
     *
     * @param  array<string, mixed>  $spec
     */
    public function authorize(Organization $company, Organization $unit, User $sender, array $spec): void
    {
        $unitIds = $this->place->subtreeIds($unit);
        if (! isset($spec['staff']) && ($spec['people'] ?? []) === [] && ! isset($spec['education'])) {
            throw NoticeException::nobody();
        }
        $all = Gate::forUser($sender)->allows('notices.send_all', $unit);
        if (! $all && (isset($spec['staff']) || ($spec['people'] ?? []) !== [])) {
            throw NoticeException::audienceNotAllowed();
        }
        $roles = $spec['staff']['role_ids'] ?? [];
        if ($roles !== [] && array_diff($roles, array_column($this->staff->roles($unit, $unitIds), 'id')) !== []) {
            throw NoticeException::invalid('role_not_here', 'audience.staff.role_ids');
        }
        if (($spec['people'] ?? []) !== [] && ! $this->staff->allMembers($unitIds, $spec['people'])) {
            throw NoticeException::invalid('person_not_here', 'audience.people');
        }
        if (! isset($spec['education'])) {
            return;
        }
        if (! $this->education->available($company)) {
            throw NoticeException::invalid('education_off', 'audience.education');
        }
        $education = $spec['education'];
        $options = $this->education->options($company, $unitIds, null, $education['session_id']);
        if (! in_array($education['session_id'], array_column($options['sessions'], 'id'), true)) {
            throw NoticeException::invalid('session_not_here', 'audience.education.session_id');
        }
        if (array_diff($education['section_ids'] ?? [], array_column($options['sections'], 'id')) !== []) {
            throw NoticeException::invalid('section_not_here', 'audience.education.section_ids');
        }
        if (! $all) {
            $visible = $this->education->visibleSections($company, $unit, $sender);
            if ($visible !== null && (($education['section_ids'] ?? []) === [] || array_diff($education['section_ids'], $visible) !== [])) {
                throw NoticeException::audienceNotAllowed();
            }
        }
    }

    /**
     * Everyone the notice reaches now, once each (a parent of two students
     * hears about each child).
     *
     * @param  array<string, mixed>  $spec
     * @return list<array<string, mixed>>
     */
    public function people(Organization $company, Organization $unit, array $spec, bool $withDues): array
    {
        $unitIds = $this->place->subtreeIds($unit);
        $groups = [
            isset($spec['staff']) ? $this->staff->staff($unitIds, $spec['staff']['role_ids'] ?? []) : [],
            $this->staff->chosen($unitIds, $spec['people'] ?? []),
            isset($spec['education']) && $this->education->available($company) ? $this->education->people($company, $unitIds, $spec['education'], $withDues) : [],
        ];
        $people = [];
        foreach (array_merge(...$groups) as $person) {
            $who = $person['user_id'] !== null ? 'u:'.$person['user_id'] : 'c:'.($person['phone'] ?? '').'|'.($person['email'] ?? '');
            $people[$who.'@'.($person['subject_id'] ?? '')] ??= $person;
        }

        return array_values($people);
    }

    /**
     * What the form can offer this sender at this unit.
     *
     * @return array<string, mixed>
     */
    public function options(Organization $company, Organization $unit, User $sender, ?string $sessionId): array
    {
        $unitIds = $this->place->subtreeIds($unit);
        $all = Gate::forUser($sender)->allows('notices.send_all', $unit);
        $education = null;
        if ($this->education->available($company)) {
            $visible = $all ? null : $this->education->visibleSections($company, $unit, $sender);
            $education = [...$this->education->options($company, $unitIds, $visible, $sessionId), 'own_sections_only' => $visible !== null, 'who' => EducationAudience::WHO];
        }

        return [
            'can_send_all' => $all,
            'roles' => $all ? $this->staff->roles($unit, $unitIds) : [],
            'education' => $education,
        ];
    }
}
