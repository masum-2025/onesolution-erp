<?php

namespace Modules\Recognition\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Localization\LanguageRegistry;
use App\Platform\Tenancy\Models\Organization;
use Modules\Recognition\Exceptions\RecognitionException;
use Modules\Recognition\Models\AwardType;

/**
 * The company's kinds of award: added, renamed and switched off (never
 * deleted, so old awards keep their kind). The usual ones can be added in
 * one go, named in every language the platform has.
 */
class AwardTypes
{
    /** The usual kinds a school or office starts with (codes; names in recognition::recognition.defaults). */
    public const DEFAULTS = ['BEST_STUDENT', 'ATTENDANCE', 'RESULT', 'SPORTS', 'CULTURE', 'CONDUCT', 'TEACHER_MONTH', 'EMPLOYEE_MONTH'];

    public function __construct(private Place $place, private AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data */
    public function save(Organization $company, ?AwardType $type, array $data, User $actor): AwardType
    {
        if ($type !== null && isset($data['base_version']) && (int) $data['base_version'] !== $type->version) {
            throw RecognitionException::versionConflict(['version' => $type->version]);
        }
        $code = isset($data['code']) ? mb_strtoupper(trim((string) $data['code'])) : $type?->code;
        if ($this->place->query(AwardType::class, $company)->where('code', $code)->when($type !== null, fn ($query) => $query->whereKeyNot($type->getKey()))->exists()) {
            throw RecognitionException::typeCodeTaken();
        }
        $row = $type ?? $this->place->query(AwardType::class, $company)->make(['organization_id' => $company->getKey()]);
        $old = $type === null ? [] : $this->snapshot($type);
        $row->fill(['code' => $code, 'is_active' => (bool) ($data['is_active'] ?? $row->is_active ?? true), 'version' => $type === null ? 1 : $type->version + 1]);
        if (array_key_exists('name', $data)) {
            $row->putTexts('name', $data['name']);
        }
        if (array_key_exists('description', $data)) {
            $row->putTexts('description', $data['description']);
        }
        $row->save();
        $this->audit->record($type === null ? 'recognition.type_added' : 'recognition.type_changed', $row, old: $old, new: $this->snapshot($row), actor: $actor, organizationId: $company->getKey());

        return $row;
    }

    /** Adds the usual kinds the company does not have yet; returns how many were added. */
    public function addDefaults(Organization $company, User $actor): int
    {
        $have = $this->place->query(AwardType::class, $company)->pluck('code')->all();
        $added = 0;
        foreach (array_diff(self::DEFAULTS, $have) as $code) {
            $names = [];
            foreach (LanguageRegistry::codes() as $locale) {
                $names[$locale] = __('recognition::recognition.defaults.'.$code, [], $locale);
            }
            $this->save($company, null, ['code' => $code, 'name' => $names], $actor);
            $added++;
        }

        return $added;
    }

    /** @return array<string, mixed> */
    private function snapshot(AwardType $type): array
    {
        return ['code' => $type->code, 'name' => $type->texts('name'), 'is_active' => $type->is_active];
    }
}
