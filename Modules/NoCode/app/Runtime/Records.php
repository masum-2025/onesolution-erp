<?php

namespace Modules\NoCode\Runtime;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\AttachedFile;
use Modules\NoCode\Models\Record;
use Modules\NoCode\Models\Sequence;
use Modules\NoCode\Models\Value;

/**
 * Records of a no-code app's entity (VB-5b), at a unit and the units below
 * it: made once per op_id, changed against their version, removed unless
 * other records link to them. Every field is kept in the record's data and,
 * where lists need it, in nocode_values (lower-cased text, numbers, dates);
 * unique fields are guarded there by a unique index. Links must point to
 * the same company. Numbers: the entity's prefix rule, the year and a
 * running count ("SR-2026-00001"). Each change is audited.
 */
class Records
{
    public function __construct(
        private TenantDatabases $databases,
        private OrganizationSettingsResolver $settings,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return Builder<T>
     */
    public function store(string $model, Organization $company): Builder
    {
        return $model::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)
            ->where((new $model)->qualifyColumn('organization_id'), $company->getKey());
    }

    /** @return Builder<Record> The entity's records at the unit and below. */
    public function query(Workspace $workspace): Builder
    {
        return $this->store(Record::class, $workspace->company)->where('app_key', $workspace->app())
            ->where('entity', $workspace->entityName())->whereIn('unit_id', $workspace->units);
    }

    public function find(Workspace $workspace, string $id): Record
    {
        return $this->query($workspace)->whereKey($id)->first() ?? throw NoCodeException::recordNotFound();
    }

    /**
     * Search (q in the entity's search fields), filters and a status.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Record>
     */
    public function search(Workspace $workspace, array $filters): Builder
    {
        $query = $this->query($workspace);
        $needle = mb_strtolower(trim((string) ($filters['q'] ?? '')));
        if ($needle !== '' && $workspace->entity['search'] !== []) {
            $like = '%'.addcslashes($needle, '%_\\').'%';
            $query->whereIn('id', $this->values($workspace)->whereIn('field', $workspace->entity['search'])->where('text_value', 'like', $like)->select('record_id'));
        }
        foreach ($workspace->entity['filters'] as $name) {
            if (! array_key_exists($name, $filters) || $filters[$name] === null || $filters[$name] === '') {
                continue;
            }
            $field = $workspace->fields()[$name];
            $values = $this->values($workspace)->where('field', $name)->select('record_id');
            $field['type'] === 'boolean'
                ? $values->where('number_value', (bool) $filters[$name] ? 1 : 0)
                : $values->where('text_value', (string) $filters[$name]);
            $query->whereIn('id', $values);
        }
        if (($filters['status'] ?? null) !== null && $workspace->entity['blocks']['workflow'] !== null) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Makes (record null) or changes a record. A new record runs the
     * entity's "created" automations in the same transaction (VB-5d-3),
     * unless an automation made it ($automated: no chains).
     *
     * @param  array<string, mixed>  $data  validated by RecordValidator
     */
    public function save(Workspace $workspace, ?Record $record, array $data, User $actor, bool $automated = false): Record
    {
        $company = $workspace->company;
        if ($record === null && ($data['op_id'] ?? null) !== null) {
            $done = $this->store(Record::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                if ($done->app_key !== $workspace->app() || $done->entity !== $workspace->entityName()) {
                    throw ValidationException::withMessages(['op_id' => __('nocode::nocode.errors.op_id_used')]);
                }

                return $done;
            }
        }
        $values = $this->clean($workspace, $data);
        $this->checkLinks($workspace, $values);

        try {
            return $this->transaction($company, function () use ($workspace, $record, $data, $values, $actor, $company, $automated) {
                if ($record !== null) {
                    $record = $this->query($workspace)->whereKey($record->getKey())->lockForUpdate()->first() ?? throw NoCodeException::recordNotFound();
                    if ($record->version !== (int) $data['base_version']) {
                        throw NoCodeException::versionConflict(['version' => $record->version]);
                    }
                    $this->guardKept($workspace, $record);
                    $old = $record->data;
                    $record->data = [...$record->data, ...$values];
                    $record->version++;
                } else {
                    $old = null;
                    $workflow = $workspace->entity['blocks']['workflow'];
                    $record = new Record([
                        'organization_id' => $company->getKey(), 'unit_id' => $workspace->unit->getKey(),
                        'app_key' => $workspace->app(), 'entity' => $workspace->entityName(),
                        'data' => $values, 'status' => $workflow['start'] ?? null,
                        'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
                    ]);
                    if ($this->hasMoney($workspace)) {
                        $record->currency = $this->settings->values($company)['currency_code'] ?? throw NoCodeException::noCurrency();
                    }
                    if (($numbering = $workspace->entity['blocks']['numbering']) !== null) {
                        $record->number = $this->nextNumber($workspace, $numbering['rule']);
                    }
                }
                $record->app_version = $workspace->install->app_version;
                $record->updated_by = $actor->getKey();
                $record->title = $this->titleOf($workspace, $record->data);
                $this->checkUnique($workspace, $record);
                $record->save();
                $this->index($workspace, $record);
                $this->audit->record("{$workspace->app()}.{$workspace->entityName()}_".($old === null ? 'created' : 'updated'), $record,
                    old: $old ?? [], new: $record->data, actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);
                if ($old === null && ! $automated) {
                    app(Automations::class)->created($workspace, $record, $actor);
                }

                return $record;
            });
        } catch (QueryException $exception) {
            // Two saves at once with the same unique value: the index decides.
            if (in_array($exception->errorInfo[0] ?? null, ['23000', '23505'], true) && str_contains($exception->getMessage(), 'nocode_values_unique_value')) {
                $first = array_values(array_filter($workspace->fields(), fn (array $field) => $field['unique']))[0]['column'] ?? 'op_id';
                throw ValidationException::withMessages([$first => __('nocode::nocode.errors.taken')]);
            }
            throw $exception;
        }
    }

    /**
     * Saves fields an automation set (VB-5d-3), inside the caller's transaction: the title
     * and the list values follow; the version stays (the step or the make already counted).
     */
    public function rewrite(Workspace $workspace, Record $record): void
    {
        $record->title = $this->titleOf($workspace, $record->data);
        $record->save();
        $this->index($workspace, $record);
    }

    /** Removed for good (the audit keeps its fields), unless other records link to it. */
    public function delete(Workspace $workspace, Record $record, int $baseVersion, User $actor): void
    {
        $company = $workspace->company;
        $paths = $this->transaction($company, function () use ($workspace, $record, $baseVersion, $actor, $company) {
            $record = $this->query($workspace)->whereKey($record->getKey())->lockForUpdate()->first() ?? throw NoCodeException::recordNotFound();
            if ($record->version !== $baseVersion) {
                throw NoCodeException::versionConflict(['version' => $record->version]);
            }
            $this->guardKept($workspace, $record);
            $links = [];
            foreach ($workspace->definition->entities() as $other) {
                foreach ($other['fields'] as $field) {
                    if ($field['type'] === 'belongs_to' && $field['entity'] === $workspace->entityName()) {
                        $links[] = [$other['name'], $field['name']];
                    }
                }
            }
            foreach ($links as [$entity, $field]) {
                $used = $this->store(Value::class, $company)->where('app_key', $workspace->app())->where('entity', $entity)
                    ->where('field', $field)->where('text_value', $record->getKey())->exists();
                if ($used) {
                    throw NoCodeException::inUse();
                }
            }
            $this->audit->record("{$workspace->app()}.{$workspace->entityName()}_deleted", $record, old: [...$record->data, 'number' => $record->number, 'status' => $record->status],
                actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);
            $this->store(Value::class, $company)->where('record_id', $record->getKey())->delete();
            // VB-5c-2: its papers go with it (the stored files once the removal is saved).
            $files = $this->store(AttachedFile::class, $company)->where('record_id', $record->getKey());
            $paths = $files->pluck('file_path')->all();
            $files->delete();
            $record->delete();

            return $paths;
        });
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }
    }

    /** The text a list or a link shows for a record. */
    public function titleOf(Workspace $workspace, array $data): ?string
    {
        $field = $workspace->fields()[$workspace->entity['title']] ?? null;
        $value = $field === null ? null : ($data[$field['column']] ?? null);
        if (is_array($value)) {
            $value = $value[app()->getLocale()] ?? $value['en'] ?? (array_values(array_filter($value))[0] ?? null);
        }

        return $value === null ? null : mb_substr((string) $value, 0, 191);
    }

    /**
     * Titles of an entity's records at the units (for link choices).
     *
     * @return array<string, string>
     */
    public function titles(Workspace $workspace, string $entity, int $limit = 1000): array
    {
        return $this->store(Record::class, $workspace->company)->where('app_key', $workspace->app())->where('entity', $entity)
            ->whereIn('unit_id', $workspace->units)->orderBy('created_at')->limit($limit)->get(['id', 'title', 'number'])
            ->mapWithKeys(fn (Record $record) => [$record->getKey() => (string) ($record->title ?? $record->number ?? $record->getKey())])->all();
    }

    public function hasMoney(Workspace $workspace): bool
    {
        return array_filter($workspace->fields(), fn (array $field) => $field['type'] === 'money') !== [];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function transaction(Organization $company, callable $callback): mixed
    {
        $connection = $this->databases->forOrganization($company);

        return $connection === $this->databases->central()
            ? DB::transaction($callback)
            : DB::connection($connection)->transaction(fn () => DB::transaction($callback));
    }

    /** A record in a kept state (locked, or waiting/decided under approval) is not changed or removed. */
    private function guardKept(Workspace $workspace, Record $record): void
    {
        if ($record->status !== null && in_array($record->status, Steps::keptStates($workspace->entity), true)) {
            throw NoCodeException::locked($record->status);
        }
        // VB-5d-1: a record in the books stays as it was posted.
        if ($record->journal_id !== null) {
            throw NoCodeException::posted();
        }
    }

    /** @return Builder<Value> */
    private function values(Workspace $workspace): Builder
    {
        return $this->store(Value::class, $workspace->company)->where('app_key', $workspace->app())->where('entity', $workspace->entityName());
    }

    /**
     * Only the entity's fields, in the types they are kept in.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(Workspace $workspace, array $data): array
    {
        $values = [];
        foreach ($workspace->fields() as $field) {
            $column = $field['column'];
            if (! array_key_exists($column, $data)) {
                continue;
            }
            $value = $data[$column];
            $values[$column] = $value === null ? null : match ($field['type']) {
                'integer', 'quantity', 'money' => (int) $value,
                'boolean' => (bool) $value,
                'translatable' => array_filter(array_map(fn ($text) => $text === null ? null : trim((string) $text), (array) $value), fn ($text) => $text !== null && $text !== '') ?: null,
                'text', 'long_text' => trim((string) $value),
                default => (string) $value,
            };
        }

        return $values;
    }

    /** @param  array<string, mixed>  $values */
    private function checkLinks(Workspace $workspace, array $values): void
    {
        foreach ($workspace->fields() as $field) {
            $id = $values[$field['column']] ?? null;
            if ($id === null) {
                continue;
            }
            $ok = match ($field['type']) {
                'belongs_to' => $this->store(Record::class, $workspace->company)->where('app_key', $workspace->app())->where('entity', $field['entity'])->whereKey($id)->exists(),
                // The blueprint needs Hrm for an employee field; its directory says who works here.
                'employee' => class_exists(EmployeeDirectory::class) && app(EmployeeDirectory::class)->find($workspace->company, $id) !== null,
                default => true,
            };
            if (! $ok) {
                throw ValidationException::withMessages([$field['column'] => __('nocode::nocode.errors.bad_link')]);
            }
        }
    }

    private function checkUnique(Workspace $workspace, Record $record): void
    {
        foreach ($workspace->fields() as $field) {
            $unique = $field['unique'] ? $this->uniqueValue($field, $record->data[$field['column']] ?? null) : null;
            if ($unique === null) {
                continue;
            }
            $taken = $this->values($workspace)->where('field', $field['name'])->where('unique_value', $unique)
                ->when($record->exists, fn ($query) => $query->where('record_id', '!=', $record->getKey()))->exists();
            if ($taken) {
                throw ValidationException::withMessages([$field['column'] => __('nocode::nocode.errors.taken')]);
            }
        }
    }

    /** One nocode_values row per field with a value (long texts are not searched). */
    private function index(Workspace $workspace, Record $record): void
    {
        $company = $workspace->company;
        $this->store(Value::class, $company)->where('record_id', $record->getKey())->delete();
        foreach ($workspace->fields() as $field) {
            $value = $record->data[$field['column']] ?? null;
            if ($value === null || $field['type'] === 'long_text') {
                continue;
            }
            $row = ['text_value' => null, 'number_value' => null, 'date_value' => null];
            match ($field['type']) {
                'text' => $row['text_value'] = mb_substr(mb_strtolower((string) $value), 0, 191),
                'translatable' => $row['text_value'] = mb_substr(mb_strtolower(implode(' ', (array) $value)), 0, 191),
                'integer', 'quantity', 'money' => $row['number_value'] = (int) $value,
                'boolean' => $row['number_value'] = $value ? 1 : 0,
                'date' => $row['date_value'] = (string) $value,
                default => $row['text_value'] = (string) $value,
            };
            (new Value)->fill([
                'organization_id' => $company->getKey(), 'record_id' => $record->getKey(),
                'app_key' => $workspace->app(), 'entity' => $workspace->entityName(), 'field' => $field['name'],
                ...$row, 'unique_value' => $field['unique'] ? $this->uniqueValue($field, $value) : null,
            ])->save();
        }
    }

    /** @param  array<string, mixed>  $field */
    private function uniqueValue(array $field, mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return mb_substr(mb_strtolower(is_array($value) ? (string) ($value['en'] ?? implode(' ', $value)) : (string) $value), 0, 191);
    }

    /** The next number, taken with the sequence row locked inside the caller's transaction. */
    private function nextNumber(Workspace $workspace, string $rule): string
    {
        $year = (int) now()->format('Y');
        $sequence = $this->store(Sequence::class, $workspace->company)->where('app_key', $workspace->app())->where('entity', $workspace->entityName())
            ->where('year', $year)->lockForUpdate()->first();
        if ($sequence === null) {
            $sequence = new Sequence;
            $sequence->fill(['organization_id' => $workspace->company->getKey(), 'app_key' => $workspace->app(), 'entity' => $workspace->entityName(), 'year' => $year, 'next' => 1]);
        }
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();
        $prefix = (string) $this->rules->get(RuntimeApps::ruleKey($workspace->app(), $rule), $this->contexts->forOrganization($workspace->unit));

        return sprintf('%s-%d-%05d', $prefix, $year, $number);
    }
}
