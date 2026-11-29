<?php

namespace App\Platform\Modules\Contracts;

/**
 * Posting keys a module makes from its own data (VB-5d-1: the keys of
 * published no-code apps), next to the ledger_accounts of manifests.
 * Accounting lists them on its posting accounts page, where each company
 * maps a key to an account; a key a source no longer gives is not used.
 *
 * Bound in the container under TAG.
 */
interface LedgerAccountSource
{
    public const TAG = 'modules.ledger_account_sources';

    /** The module that posts with the keys (its on/off shows on Accounting's page). */
    public function module(): string;

    /**
     * Keys in the manifest's ledger_accounts shape, keyed "{owner}.{name}".
     *
     * @return array<string, array{label: string, type: string}>
     */
    public function accounts(): array;
}
