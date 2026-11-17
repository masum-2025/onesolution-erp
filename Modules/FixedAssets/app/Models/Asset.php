<?php

namespace Modules\FixedAssets\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One thing the company keeps, where it is, what it cost, what it has lost in value and who holds it. */
#[Fillable(['organization_id', 'unit_id', 'category_id', 'tag_seq', 'tag_no', 'serial_no', 'search_text', 'location', 'supplier', 'acquired_on', 'warranty_until',
    'cost_minor', 'residual_minor', 'currency', 'method', 'life_months', 'rate_bp', 'depreciation_from', 'depreciated_to', 'opening_depreciation_minor', 'accumulated_minor',
    'paid_by', 'journal_id', 'status', 'condition', 'holder_type', 'holder_id', 'holder_name', 'document_path', 'document_mime', 'note', 'created_by', 'op_id', 'version'])]
class Asset extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    public const STATUSES = ['in_use', 'in_store', 'under_repair', 'disposed'];

    public const CONDITIONS = ['good', 'fair', 'poor'];

    public const PAID_BY = ['cash', 'bank', 'payable', 'none'];

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $attributes = ['status' => 'in_store', 'condition' => 'good', 'paid_by' => 'none', 'accumulated_minor' => 0, 'opening_depreciation_minor' => 0, 'residual_minor' => 0, 'version' => 1];

    /** Cost less what it has lost so far. */
    public function bookValue(): int
    {
        return $this->cost_minor - $this->accumulated_minor;
    }

    protected $table = 'fixed_assets';

    protected function casts(): array
    {
        return [
            'acquired_on' => 'immutable_date', 'warranty_until' => 'immutable_date', 'depreciation_from' => 'immutable_date', 'depreciated_to' => 'immutable_date',
            'cost_minor' => 'integer', 'residual_minor' => 'integer', 'opening_depreciation_minor' => 'integer', 'accumulated_minor' => 'integer',
            'life_months' => 'integer', 'rate_bp' => 'integer', 'tag_seq' => 'integer', 'version' => 'integer',
        ];
    }
}
