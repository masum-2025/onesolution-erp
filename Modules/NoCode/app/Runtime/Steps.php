<?php

namespace Modules\NoCode\Runtime;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Validation\ValidationException;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\Decision;
use Modules\NoCode\Models\Record;

/**
 * Workflow steps and approval on no-code records (VB-5b-2), the same way a
 * generated module's service does them: a step starts from one of its
 * states, with the record's version; "not by maker" steps refuse the one
 * who made it; with approval, sending keeps the sender (at or under the
 * limit rule it is approved at once), the sender never decides, turning
 * down needs a note and each decision is kept for good. Then the step's
 * automations run (VB-5d-3, Automations). With ledger_posting
 * the step posts the record (VB-5d-1, Posting). Records in a kept
 * state are not changed or removed (Records asks keptStates()).
 */
class Steps
{
    public function __construct(
        private Records $records,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
        private Posting $posting,
        private Automations $automations,
    ) {}

    /**
     * The step's rule, or null when the entity has no such step.
     *
     * @return array{from: list<string>, to: string, permission: string, not_by_maker: bool}|null
     */
    public function step(Workspace $workspace, string $step): ?array
    {
        return $workspace->entity['blocks']['workflow']['transitions'][$step] ?? null;
    }

    /**
     * States where a record is kept as it is: with approval, waiting, approved and after it
     * (the "frozen" states); otherwise the workflow's locked states.
     *
     * @return list<string>
     */
    public static function keptStates(array $entity): array
    {
        $blocks = $entity['blocks'];
        if ($blocks['workflow'] === null) {
            return [];
        }

        return $blocks['approval'] !== null ? $blocks['approval']['frozen'] : $blocks['workflow']['locked'];
    }

    public function move(Workspace $workspace, Record $record, string $step, int $baseVersion, User $actor, ?string $note = null): Record
    {
        $rule = $this->step($workspace, $step) ?? throw NoCodeException::unknownStep();
        $company = $workspace->company;

        return $this->records->transaction($company, function () use ($workspace, $record, $step, $rule, $baseVersion, $actor, $note, $company) {
            $record = $this->records->query($workspace)->whereKey($record->getKey())->lockForUpdate()->first() ?? throw NoCodeException::recordNotFound();
            if ($record->version !== $baseVersion) {
                throw NoCodeException::versionConflict(['version' => $record->version, 'status' => $record->status]);
            }
            if (! in_array($record->status, $rule['from'], true)) {
                throw NoCodeException::wrongStatus((string) $record->status);
            }
            if ($rule['not_by_maker'] && $record->created_by === $actor->getKey()) {
                throw NoCodeException::notByMaker();
            }
            $approval = $workspace->entity['blocks']['approval'];
            $deciding = $approval !== null && in_array($step, array_filter([$approval['approve'], $approval['reject']]), true);
            $note = trim((string) $note) === '' ? null : mb_substr(trim((string) $note), 0, 500);
            if ($deciding && $record->submitted_by === $actor->getKey()) {
                throw NoCodeException::notBySubmitter();
            }
            if ($deciding && $step === $approval['reject'] && $note === null) {
                throw ValidationException::withMessages(['note' => __('nocode::nocode.errors.note_required')]);
            }

            $from = (string) $record->status;
            $record->status = $rule['to'];
            $outcome = $deciding ? ($step === $approval['approve'] ? 'approved' : 'rejected') : null;
            if ($approval !== null && in_array($record->status, $approval['waiting'], true)) {
                $record->submitted_by = $actor->getKey();
                if ($this->withinLimit($workspace, $record, $approval)) {
                    $record->status = $approval['approved'];
                    $outcome = 'auto';
                }
            }
            $record->updated_by = $actor->getKey();
            $record->version++;
            $record->save();
            $this->audit->record("{$workspace->app()}.{$workspace->entityName()}_{$step}", $record, old: ['status' => $from], new: ['status' => $record->status],
                actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);
            if ($outcome !== null) {
                (new Decision)->fill([
                    'organization_id' => $company->getKey(), 'app_key' => $workspace->app(), 'entity' => $workspace->entityName(),
                    'record_id' => $record->getKey(), 'step' => $step, 'outcome' => $outcome, 'from_status' => $from,
                    'to_status' => (string) $record->status, 'note' => $note, 'decided_by' => $actor->getKey(),
                ])->save();
            }
            // VB-5d-3: the step's automations, before posting (what they set is in the record posted).
            $this->automations->stepped($workspace, $record, $step, $from, $actor);
            // VB-5d-1: into the books (or back out) when the record reaches the posting state.
            $this->posting->after($workspace, $record, $actor);

            return $record;
        });
    }

    /**
     * Every decision on the record, oldest first, with the names of who took them.
     *
     * @return list<array<string, mixed>>
     */
    public function decisions(Workspace $workspace, Record $record): array
    {
        $decisions = $this->records->store(Decision::class, $workspace->company)->where('app_key', $workspace->app())
            ->where('entity', $workspace->entityName())->where('record_id', $record->getKey())->orderBy('created_at')->orderBy('id')->get();
        $names = User::query()->whereKey($decisions->pluck('decided_by')->unique()->values()->all())->pluck('name', 'id')->all();

        return $decisions->map(fn (Decision $decision) => [
            'id' => $decision->getKey(), 'step' => $decision->step, 'outcome' => $decision->outcome,
            'from_status' => $decision->from_status, 'to_status' => $decision->to_status, 'note' => $decision->note,
            'decided_by' => $decision->decided_by, 'decided_by_name' => $names[$decision->decided_by] ?? null,
            'created_at' => $decision->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * At or under the limit rule at the record's unit, in its currency; no limit set: it waits.
     *
     * @param  array<string, mixed>  $approval
     */
    private function withinLimit(Workspace $workspace, Record $record, array $approval): bool
    {
        if ($approval['rule'] === null) {
            return false;
        }
        $amount = $record->data[$approval['column']] ?? null;
        $unit = Organization::query()->find($record->unit_id) ?? $workspace->unit;
        $limit = $this->rules->get(RuntimeApps::ruleKey($workspace->app(), $approval['rule']), $this->contexts->forOrganization($unit));

        return is_array($limit) && $amount !== null && ($limit['currency'] ?? null) === $record->currency
            && (int) $amount <= (int) ($limit['amount'] ?? -1);
    }
}
