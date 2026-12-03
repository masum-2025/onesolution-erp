<?php

namespace Modules\DealerSales\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A dealer's health score on one day (DL-3a-2). Written only by Services\HealthScores. */
#[Fillable(['organization_id', 'unit_id', 'dealer_id', 'scored_on', 'score', 'parts', 'warned', 'held'])]
class HealthScore extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    /** The parts of the score, each 0–100 (weights: rule dealer_sales.health_score_weights). */
    public const PARTS = ['payment_days', 'bounces', 'growth', 'returns', 'credit_use'];

    protected $table = 'ds_health_scores';

    protected function casts(): array
    {
        return ['scored_on' => 'immutable_date', 'score' => 'integer', 'parts' => 'array', 'warned' => 'boolean', 'held' => 'boolean'];
    }
}
