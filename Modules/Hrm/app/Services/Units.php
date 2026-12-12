<?php

namespace Modules\Hrm\Services;

use App\Platform\Tenancy\Enums\OrganizationStatus;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Modules\Hrm\Exceptions\HrmException;

/**
 * Where people can work: a company (or a personal workspace) and its
 * branches and departments; never a group on its own.
 */
class Units
{
    public function companyOf(Organization $unit): Organization
    {
        if (in_array($unit->type, [OrganizationType::Company, OrganizationType::Personal], true)) {
            return $unit;
        }

        if ($unit->type === OrganizationType::Group) {
            throw HrmException::notCompanyUnit();
        }

        return Organization::query()
            ->whereKey($unit->ancestorIds())
            ->whereIn('type', [OrganizationType::Company->value, OrganizationType::Personal->value])
            ->orderByDesc('depth')
            ->first() ?? throw HrmException::notCompanyUnit();
    }

    /** Nobody is hired into, or moved to, a closed (suspended or archived) branch or department. */
    public function assertOpen(Organization $unit): void
    {
        if ($unit->status !== OrganizationStatus::Active) {
            throw HrmException::unitClosed();
        }
    }

    /**
     * Where a unit sits for people: its branch (or the company, or a
     * sub-branch) and its department, if the unit is one. A sub-department
     * sits in the nearest unit above it that is not a department; trail is
     * the departments from that place down to the unit ("Production",
     * "Cutting").
     *
     * @param  (callable(string): ?Organization)|null  $find  looks a unit up by id (callers pass their own memo)
     * @return array{place: string, department: string|null, trail: list<string>}
     */
    public function placeOf(Organization $unit, ?callable $find = null): array
    {
        if ($unit->type !== OrganizationType::Department || $unit->parent_id === null) {
            return ['place' => $unit->getKey(), 'department' => null, 'trail' => []];
        }

        $find ??= fn (string $id): ?Organization => Organization::query()->find($id);
        $trail = [$unit->getKey()];
        $current = $unit;
        // The tree is at most tenancy.max_depth deep, so this walk is short.
        while ($current->parent_id !== null && ($parent = $find($current->parent_id)) !== null) {
            if ($parent->type !== OrganizationType::Department) {
                return ['place' => $parent->getKey(), 'department' => $unit->getKey(), 'trail' => array_reverse($trail)];
            }
            $trail[] = $parent->getKey();
            $current = $parent;
        }

        // Only departments above (cannot happen under the structure rule): the top one is the place.
        return ['place' => $current->parent_id ?? $current->getKey(), 'department' => $unit->getKey(), 'trail' => array_reverse($trail)];
    }

    /**
     * The unit's short code for employee codes: its settings "code", else the
     * first letters of its name.
     */
    public function codeOf(Organization $unit): string
    {
        $code = $unit->settings['code'] ?? null;
        if (is_string($code) && $code !== '') {
            return strtoupper($code);
        }

        $name = $unit->texts('name')['en'] ?? $unit->displayName();
        $letters = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $name));

        return substr($letters, 0, 3) ?: 'U';
    }
}
