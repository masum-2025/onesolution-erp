<?php

namespace Modules\Library\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One physical copy of a book, with its own accession number. */
#[Fillable(['organization_id', 'book_id', 'unit_id', 'accession_seq', 'accession_no', 'barcode', 'status', 'acquired_on', 'note', 'version'])]
class Copy extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'library_copies';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['accession_seq' => 'integer', 'acquired_on' => 'date', 'version' => 'integer'];
    }
}
