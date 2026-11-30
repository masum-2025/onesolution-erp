<?php

namespace Modules\NoCode\Runtime;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Notifications\Services\Notifier;
use App\Platform\Notifications\Services\Recipients;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\NoCode\Models\Record;

/**
 * An entity's whitelisted automations (VB-5d-3; checked by the generator's
 * AutomationCheck), run inside the transaction of the make or the step that
 * starts them: when one fails, nothing of the make or step is kept and the
 * message names the automation. Three actions only:
 *
 *   set_field      a fixed value ("today" in the company's time zone) on
 *                  the record itself; the version stays the step's
 *   notify         the maker, the one who sent it, or the app's approvers,
 *                  still members at the record's unit, never the one who
 *                  acted; sent after the commit, in each person's language
 *   create_record  a record of the same app at the record's unit, by the
 *                  one who acted, checked like typed input, its op id from
 *                  the record, its version, the automation and the action
 *
 * No chains: what an automation sets or makes starts no automation.
 */
class Automations
{
    public function __construct(
        private Records $records,
        private RecordValidator $validator,
        private Posting $posting,
        private Recipients $recipients,
        private Notifier $notifier,
        private AuditLogger $audit,
    ) {}

    /** A record was just made (not by an automation). */
    public function created(Workspace $workspace, Record $record, User $actor): void
    {
        $this->run($workspace, $record, $actor, fn (array $automation) => $automation['on'] === 'created');
    }

    /** A step was just taken; "state" automations run when the record arrived at a new state. */
    public function stepped(Workspace $workspace, Record $record, string $step, string $from, User $actor): void
    {
        $this->run($workspace, $record, $actor, fn (array $automation) => ($automation['on'] === 'step' && $automation['step'] === $step)
            || ($automation['on'] === 'state' && $automation['state'] === $record->status && $from !== $record->status));
    }

    /** @param  callable(array<string, mixed>): bool  $matches */
    private function run(Workspace $workspace, Record $record, User $actor, callable $matches): void
    {
        $set = false;
        foreach ($workspace->entity['automations'] ?? [] as $index => $automation) {
            if (! $matches($automation)) {
                continue;
            }
            foreach ($automation['do'] as $number => $action) {
                $done = match ($action['action']) {
                    'set_field' => $this->setField($workspace, $record, $action),
                    'notify' => $this->notify($workspace, $record, $action, $actor),
                    'create_record' => $this->createRecord($workspace, $record, $action, $actor, $index, $number),
                };
                $set = $set || $action['action'] === 'set_field';
                $this->audit->record("{$workspace->app()}.{$workspace->entityName()}_automation", $record,
                    new: ['automation' => $index + 1, 'action' => $action['action'], ...$done],
                    actor: $actor, organizationId: $workspace->company->getKey(), partnerId: $workspace->company->partner_id);
            }
        }
        if ($set) {
            $this->records->rewrite($workspace, $record);
        }
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed> what the audit keeps
     */
    private function setField(Workspace $workspace, Record $record, array $action): array
    {
        $value = $this->value($workspace, $action['type'], $action['value']);
        $record->data = [...$record->data, $action['column'] => $value];

        return ['field' => $action['field'], 'value' => $value];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function notify(Workspace $workspace, Record $record, array $action, User $actor): array
    {
        $unit = Organization::query()->find($record->unit_id) ?? $workspace->unit;
        $members = $this->recipients->holding($workspace->permission('view'), $unit);
        $people = match ($action['to']) {
            'maker' => $members->where('id', $record->created_by),
            'submitter' => $record->submitted_by === null ? $members->take(0) : $members->where('id', $record->submitted_by),
            'approvers' => $this->recipients->holding($workspace->permission('approve'), $unit),
        };
        $people = $people->reject(fn (User $user) => $user->getKey() === $actor->getKey())->values();
        if ($people->isEmpty()) {
            return ['to' => $action['to'], 'people' => 0];
        }
        $company = $workspace->company;
        $name = $workspace->definition->data['name'];
        $this->notifier->notify('nocode.automation', $people, fn (string $locale) => [
            'organization' => (string) $company->name,
            'app' => (string) ($name[$locale] ?? $name['en']),
            'record' => (string) ($record->number ?? $record->title ?? $record->getKey()),
            'message' => (string) ($action['message'][$locale] ?? $action['message']['en']),
        ], Partner::query()->find($company->partner_id), $company,
            "/no-code/{$workspace->app()}/".str_replace('_', '-', $workspace->entity['plural_name']));

        return ['to' => $action['to'], 'people' => $people->count()];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function createRecord(Workspace $workspace, Record $record, array $action, User $actor, int $index, int $number): array
    {
        $unit = Organization::query()->find($record->unit_id) ?? $workspace->unit;
        $target = new Workspace($unit, $workspace->company, $workspace->units, $workspace->install, $workspace->publication,
            $workspace->definition, $workspace->definition->entities()[$action['entity']]);
        $data = [];
        foreach ($action['fields'] as $column => $spec) {
            $type = collect($target->fields())->firstWhere('column', $column)['type'] ?? 'text';
            $value = array_key_exists('from', $spec) ? ($record->data[$spec['from']] ?? null) : $this->value($workspace, $type, $spec['value']);
            if ($value !== null) {
                $data[$column] = $value;
            }
        }
        if ($action['link'] !== null) {
            $data[$action['link']] = (string) $record->getKey();
        }
        $rules = $this->validator->rules($target, true);
        unset($rules['op_id'], $rules['base_version']);
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            throw ValidationException::withMessages(['automation' => __('nocode::nocode.errors.automation_failed', [
                'number' => $index + 1, 'reason' => (string) $validator->errors()->first(),
            ])]);
        }
        $made = $this->records->save($target, null, [...$validator->validated(), 'op_id' => "auto-{$record->getKey()}-{$record->version}-{$index}-{$number}"], $actor, automated: true);

        return ['entity' => $action['entity'], 'record_id' => (string) $made->getKey()];
    }

    private function value(Workspace $workspace, string $type, mixed $value): mixed
    {
        return $type === 'date' && $value === 'today' ? $this->posting->today($workspace) : $value;
    }
}
