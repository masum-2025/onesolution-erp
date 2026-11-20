<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One document of a set's checklist: reference, date, done, and a scan outside public storage.
 */
#[Fillable(['organization_id', 'export_doc_id', 'document', 'required', 'ref_no', 'issued_on', 'done', 'file_path', 'mime', 'size_bytes', 'note'])]
class ExportDocItem extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_export_doc_items';

    protected $attributes = ['required' => true, 'done' => false];

    protected function casts(): array
    {
        return ['issued_on' => 'immutable_date', 'required' => 'boolean', 'done' => 'boolean', 'size_bytes' => 'integer'];
    }
}
