<?php

namespace App\Platform\Demo\Events;

use App\Models\User;
use App\Platform\Demo\Models\Demo;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A product demo was set up. Modules add what the demo company shows (a school
 * website, for one) through their own services; nothing here knows them.
 */
class DemoPrepared
{
    use Dispatchable;

    public function __construct(public Demo $demo, public User $actor) {}
}
