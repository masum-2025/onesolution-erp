<?php

namespace Modules\NoCode\Runtime;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Modules\Accounting\Ledger\LedgerEntry;
use Modules\Accounting\Ledger\LedgerLine;
use Modules\Accounting\Services\Ledger;
use Modules\NoCode\Events\RecordPosted;
use Modules\NoCode\Models\Record;

/**
 * The ledger_posting block of no-code records (VB-5d-1), as a generated
 * module does it: when a record reaches the state the "on" step leads to,
 * its money field goes into the company's books through Accounting's
 * Ledger (the app's two posting keys, the op id per record, so once), and
 * out again once when it reaches the "reverse_on" step's state. Called
 * inside the step's transaction: when Accounting refuses (books not set up,
 * a key not mapped to an account, Accounting off) the step is not taken and
 * Accounting's message says what to set up. Nothing for no amount.
 */
class Posting
{
    public function __construct(private OrganizationSettingsResolver $settings, private AuditLogger $audit) {}

    public function after(Workspace $workspace, Record $record, User $actor): void
    {
        $ledger = $workspace->entity['blocks']['ledger_posting'] ?? null;
        if ($ledger === null) {
            return;
        }
        $amount = (int) ($record->data[$ledger['column']] ?? 0);
        $back = $ledger['reverses_at'] !== null && $record->status === $ledger['reverses_at']
            && $record->journal_id !== null && $record->reversal_journal_id === null;
        if ($amount <= 0 || (! $back && ($record->status !== $ledger['posts_at'] || $record->journal_id !== null))) {
            return;
        }
        $company = $workspace->company;
        [$debit, $credit] = $back ? [$ledger['credit']['key'], $ledger['debit']['key']] : [$ledger['debit']['key'], $ledger['credit']['key']];
        $kind = $back ? 'reverse' : 'post';
        $date = $ledger['date'] === null ? null : ($record->data[$ledger['date']] ?? null);
        $journal = app(Ledger::class)->post($company, new LedgerEntry(
            opId: "nocode-{$record->getKey()}-{$kind}",
            entryDate: $back || ! is_string($date) ? $this->today($workspace) : $date,
            narration: __("{$workspace->app()}::messages.narration.{$workspace->entityName()}_{$kind}", ['record' => (string) ($record->number ?? $record->title ?? $record->getKey())]),
            sourceModule: $workspace->app(),
            sourceType: $workspace->entityName(),
            sourceId: (string) $record->getKey(),
            currency: (string) $record->currency,
            lines: [LedgerLine::debit($debit, $amount), LedgerLine::credit($credit, $amount)],
        ));
        $record->forceFill([$back ? 'reversal_journal_id' : 'journal_id' => $journal->id])->save();
        $this->audit->record("{$workspace->app()}.{$workspace->entityName()}_".($back ? 'posted_back' : 'posted'), $record,
            new: ['journal_id' => $journal->id, 'amount_minor' => $amount, 'currency' => $record->currency],
            actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);
        RecordPosted::dispatch((string) $company->getKey(), $workspace->app(), $workspace->entityName(), (string) $record->getKey(), $journal->id, $back);
    }

    /** Today where the company is (its time zone). */
    private function today(Workspace $workspace): string
    {
        $zone = $this->settings->values($workspace->company)['timezone'] ?? 'UTC';

        return now()->setTimezone($zone ?: 'UTC')->toDateString();
    }
}
