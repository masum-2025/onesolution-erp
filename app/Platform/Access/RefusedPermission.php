<?php

namespace App\Platform\Access;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\Response;

/**
 * A "no" from a permission check that remembers which permission was asked
 * for (any one of the list would have been enough). The text is worked out
 * only when someone reads it: most checks just decide what a screen shows.
 */
final class RefusedPermission extends Response
{
    /**
     * @param  list<string>  $permissions
     */
    public function __construct(public readonly array $permissions, public readonly ?Organization $target)
    {
        parent::__construct(false);
    }

    public function message(): string
    {
        return app(RefusalExplainer::class)->explain($this->permissions, $this->target)['message'] ?? __('tenancy.errors.forbidden');
    }
}
