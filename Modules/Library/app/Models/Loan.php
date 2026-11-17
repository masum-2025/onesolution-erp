<?php

namespace Modules\Library\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One copy lent to one member. */
#[Fillable(['organization_id', 'unit_id', 'copy_id', 'book_id', 'member_id', 'status', 'issued_on', 'due_on', 'returned_on', 'renewals', 'return_condition', 'reminded_on', 'issued_by', 'returned_by', 'op_id', 'return_op_id', 'version'])]
class Loan extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'library_loans';

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'due_on' => 'date', 'returned_on' => 'date', 'reminded_on' => 'date', 'renewals' => 'integer', 'version' => 'integer'];
    }
}
