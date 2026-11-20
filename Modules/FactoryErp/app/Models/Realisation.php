<?php

namespace Modules\FactoryErp\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Money the buyer's bank paid for an export document set; append-only (a reversal is another row with reverses_id). BTB L/Cs it paid in RealisationBtb.
 */
#[Fillable(['organization_id', 'unit_id', 'export_doc_id', 'lc_id', 'reverses_id', 'received_on', 'currency', 'amount_minor', 'short_minor', 'short_reason',
    'bank_charges_minor', 'btb_minor', 'erq_minor', 'net_minor', 'rate_micro', 'own_currency', 'own_amount_minor', 'own_short_minor', 'own_charges_minor',
    'own_erq_minor', 'own_fx_minor', 'receipts', 'journal_id', 'bank_ref', 'note', 'op_id', 'created_by'])]
class Realisation extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected $table = 'fac_realisations';

    protected function casts(): array
    {
        return [
            'received_on' => 'immutable_date', 'amount_minor' => 'integer', 'short_minor' => 'integer', 'bank_charges_minor' => 'integer', 'btb_minor' => 'integer',
            'erq_minor' => 'integer', 'net_minor' => 'integer', 'rate_micro' => 'integer', 'own_amount_minor' => 'integer', 'own_short_minor' => 'integer',
            'own_charges_minor' => 'integer', 'own_erq_minor' => 'integer', 'own_fx_minor' => 'integer', 'receipts' => 'array',
        ];
    }
}
