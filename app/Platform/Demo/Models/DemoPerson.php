<?php

namespace App\Platform\Demo\Models;

use App\Platform\Access\Models\Role;
use App\Platform\Demo\Services\DemoPeople;
use App\Platform\Portal\PortalSubjects;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Lang;

/**
 * Whom a demo can be seen as (SHOW-5h): one of the demo data's own people (read-only,
 * "@demo.test"), one per role. kind: staff | portal (the owner is the demo's visitor). Central (platform) data.
 */
#[Table('platform_demo_people')]
#[Fillable(['demo_id', 'membership_id', 'role_id', 'kind', 'sort_order', 'is_shown'])]
class DemoPerson extends Model
{
    use HasUlids;

    public const STAFF = 'staff';

    public const PORTAL = 'portal';

    protected function casts(): array
    {
        return ['is_shown' => 'boolean', 'sort_order' => 'integer'];
    }

    public function demo(): BelongsTo
    {
        return $this->belongsTo(Demo::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(OrganizationMembership::class, 'membership_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * What the button says: the role's name (translatable); in the portal the kind of record
     * ("Student", "Patient") or, for a relation other than self, "Guardian (Student)"; else "Portal".
     */
    public function label(?string $locale = null): string
    {
        if ($this->role !== null) {
            return $this->role->displayName($locale);
        }
        $link = $this->kind === self::PORTAL && $this->membership !== null ? app(DemoPeople::class)->link($this->membership) : null;
        $subjects = app(PortalSubjects::class);
        if ($link === null || ! $subjects->has($link->subject_type)) {
            return __('demo.people.'.$this->kind, [], $locale);
        }
        $kind = rescue(fn () => $subjects->provider($link->subject_type)->label($locale), null, false);
        if ($kind === null) {
            return __('demo.people.'.$this->kind, [], $locale);
        }

        // A relation without a name of its own (a project's "client") is the kind of record alone.
        $relation = 'demo.people.relations.'.$link->relation;

        return $link->relation === 'self' || ! Lang::has($relation, $locale) ? $kind : __('demo.people.related', ['relation' => __($relation, [], $locale), 'kind' => $kind], $locale);
    }

    /** One line on what this person sees: the role's own description, if it has one. */
    public function hint(?string $locale = null): ?string
    {
        return $this->role?->displayDescription($locale) ?? ($this->kind === self::STAFF ? null : __('demo.people.'.$this->kind.'_hint', [], $locale));
    }
}
