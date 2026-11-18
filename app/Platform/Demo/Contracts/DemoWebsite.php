<?php

namespace App\Platform\Demo\Contracts;

use App\Platform\Tenancy\Models\Organization;

/**
 * A module that gives organizations a public website (EduWebsite today; a
 * hospital or shop website later) tells the demos where a demo company's site
 * is. "/demo/{product}" shows that site first, else the demo software.
 * Implementations are tagged "demo.websites".
 */
interface DemoWebsite
{
    public const TAG = 'demo.websites';

    /** The full address of the organization's published website, or null (none, not published, module off). */
    public function address(Organization $organization): ?string;
}
