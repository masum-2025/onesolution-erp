<?php

namespace Modules\FixedAssets\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Accounting\Exceptions\AccountingException;
use Modules\Accounting\Ledger\LedgerEntry;
use Modules\Accounting\Ledger\LedgerLine;
use Modules\Accounting\Services\Ledger;

/**
 * Asset entries into the books, only where the company keeps them
 * (Accounting on and set up), through Accounting's public Ledger. Books not
 * set up yet: nothing is posted and the register still works. Any other
 * refusal (a closed period, a key with no account) stops the action, with
 * Accounting's own message. The op id makes a posting happen once.
 */
class Postings
{
    public function __construct(private ModuleResolver $modules) {}

    /**
     * The journal id, or null when nothing was posted.
     *
     * @param  list<LedgerLine>  $lines
     */
    public function post(Organization $company, string $opId, CarbonImmutable $date, string $narration, string $sourceType, string $sourceId, string $currency, array $lines): ?string
    {
        $lines = array_values(array_filter($lines, fn (LedgerLine $line) => $line->debitMinor + $line->creditMinor > 0));
        if ($lines === [] || ! class_exists(Ledger::class) || ! $this->modules->isEnabled('accounting', $company)) {
            return null;
        }

        try {
            return app(Ledger::class)->post($company, new LedgerEntry(
                opId: $opId,
                entryDate: $date->toDateString(),
                narration: $narration,
                sourceModule: 'fixed_assets',
                sourceType: $sourceType,
                sourceId: $sourceId,
                currency: $currency,
                lines: $lines,
            ))->id;
        } catch (AccountingException $exception) {
            if ($exception->errorCode() === 'not_set_up') {
                return null;
            }
            throw $exception;
        }
    }
}
