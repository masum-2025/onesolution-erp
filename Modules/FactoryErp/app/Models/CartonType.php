<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A box the company packs in: outer size in mm, empty weight in grams, at most how many pieces (null: any).
 */
#[Fillable(['organization_id', 'code', 'name', 'length_mm', 'width_mm', 'height_mm', 'tare_grams', 'max_pieces', 'is_active', 'version'])]
class CartonType extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $attributes = ['is_active' => true, 'version' => 1, 'tare_grams' => 0];

    protected $table = 'fac_carton_types';

    protected function casts(): array
    {
        return ['length_mm' => 'integer', 'width_mm' => 'integer', 'height_mm' => 'integer', 'tare_grams' => 'integer', 'max_pieces' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }

    /** Outer volume in cubic centimetres (rounded). */
    public function volumeCm3(): int
    {
        return intdiv($this->length_mm * $this->width_mm * $this->height_mm + 500, 1000);
    }
}
