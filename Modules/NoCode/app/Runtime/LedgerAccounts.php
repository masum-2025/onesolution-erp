<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Modules\Contracts\LedgerAccountSource;
use App\Platform\Studio\Services\RuntimeApps;

/**
 * The posting keys of published no-code apps (VB-5d-1), as a generated
 * module declares them: "{app}.{name}" with its kind of account and its
 * label ("{app}::module.posting_keys.{name}", the texts RuntimeApps loads).
 */
class LedgerAccounts implements LedgerAccountSource
{
    public function __construct(private RuntimeApps $apps) {}

    public function module(): string
    {
        return RuntimeApps::MODULE;
    }

    public function accounts(): array
    {
        $accounts = [];
        foreach ($this->apps->all() as $key => $app) {
            foreach ($app['definition']->entities() as $entity) {
                if (($ledger = $entity['blocks']['ledger_posting']) === null) {
                    continue;
                }
                foreach (['debit', 'credit'] as $side) {
                    $accounts[$ledger[$side]['key']] = ['label' => "{$key}::module.posting_keys.{$ledger[$side]['name']}", 'type' => $ledger[$side]['type']];
                }
            }
        }

        return $accounts;
    }
}
