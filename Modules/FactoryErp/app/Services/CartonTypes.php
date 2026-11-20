<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\CartonType;

/**
 * The company's boxes for packing (set up by a factory manager). Turned
 * off instead of deleted, so old packing lists keep their box. Audited.
 */
class CartonTypes
{
    public function __construct(private Floor $floor, private AuditLogger $audit) {}

    /** @return Collection<int, CartonType> */
    public function list(Organization $company, bool $activeOnly): Collection
    {
        return $this->floor->query(CartonType::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))->orderBy('code')->get();
    }

    /**
     * @param  array<string, mixed>  $data  Validated by CartonTypeRequest.
     */
    public function save(Organization $company, ?CartonType $type, array $data, User $actor): CartonType
    {
        return $this->floor->transaction($company, function () use ($company, $type, $data, $actor) {
            if ($type !== null) {
                $type = $this->floor->query(CartonType::class, $company)->whereKey($type->getKey())->lockForUpdate()->firstOrFail();
                if ($type->version !== (int) $data['base_version']) {
                    throw FactoryException::versionConflict(['version' => $type->version]);
                }
            }
            if (isset($data['code'])) {
                $data['code'] = strtoupper((string) $data['code']);
                $taken = $this->floor->query(CartonType::class, $company)->where('code', $data['code'])
                    ->when($type !== null, fn ($query) => $query->whereKeyNot($type->getKey()))->exists();
                if ($taken) {
                    throw ValidationException::withMessages(['code' => __('factory_erp::factory.validation.carton_code_taken')]);
                }
            }
            $fields = array_intersect_key($data, array_flip(['code', 'name', 'length_mm', 'width_mm', 'height_mm', 'tare_grams', 'max_pieces', 'is_active']));
            $old = $type?->only(array_keys($fields));
            if ($type === null) {
                $type = $this->floor->query(CartonType::class, $company)->create(['organization_id' => $company->getKey(), ...$fields]);
            } else {
                $type->fill($fields);
                $type->version++;
                $type->save();
            }
            $this->audit->record('factory_erp.carton_type_saved', $type, old: $old ?? [], new: $type->only(array_keys($fields)), actor: $actor, organizationId: $company->getKey());

            return $type;
        });
    }
}
