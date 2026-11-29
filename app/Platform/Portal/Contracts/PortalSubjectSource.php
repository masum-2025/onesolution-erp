<?php

namespace App\Platform\Portal\Contracts;

use App\Platform\Tenancy\Models\Organization;

/**
 * Portal record kinds a module makes from its own data (VB-5d-2: the
 * portal entities of published no-code apps), next to the manifests'
 * "portal_subjects". Read fresh on every question, so a newly approved app
 * counts at once; a key a manifest already uses is never taken over.
 *
 * Bound in the container under TAG.
 */
interface PortalSubjectSource
{
    public const TAG = 'portal.subject_sources';

    /** The module the kinds belong to (they are usable only while it is on). */
    public function module(): string;

    /**
     * The kinds, keyed "{owner}.{kind}" like a manifest's.
     *
     * @return array<string, PortalSubjectProvider>
     */
    public function providers(): array;

    /** Whether the kind can be used in this organization now (e.g. the app installed and on). */
    public function usableIn(string $key, Organization $organization): bool;
}
