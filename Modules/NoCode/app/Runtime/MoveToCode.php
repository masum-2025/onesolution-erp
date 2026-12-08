<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Audit\AuditLogger;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Databases\TenantDatabases;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\NoCode\Events\RecordsMoved;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\Install;
use Modules\NoCode\Models\Move;

/**
 * VB-6d-2: a promoted app's records move into its code module, one company
 * at a time, all or none. The module was generated from the same blueprint
 * (Studio Promotions), so its tables are the blueprint's: each record keeps
 * its ULID (links, files and journals stay right), number, status, version,
 * op id and maker; approval decisions, files and number sequences go with
 * them. The company's install is then switched off; the no-code rows are
 * kept. This handover is the one place where NoCode writes another module's
 * tables: both sides are defined by the generator from one blueprint.
 */
class MoveToCode
{
    private const CHUNK = 200;

    public function __construct(private TenantDatabases $databases, private RuntimeApps $runtime, private ModuleRegistry $registry, private AuditLogger $audit) {}

    /** The promoted version, read as the generator reads it: the module's tables. */
    public function definition(string $app): ModuleDefinition
    {
        $key = StudioAppKey::query()->where('key', $app)->whereNotNull('promoted_at')->first() ?? throw NoCodeException::notPromoted();
        if (! $this->registry->has($app)) {
            throw NoCodeException::moduleNotDeployed();
        }
        $publication = StudioPublication::query()->where('partner_id', $key->partner_id)->where('key', $app)->where('version', $key->promoted_version)->first();

        return ($publication === null ? null : $this->runtime->definition($publication)) ?? throw NoCodeException::notPromoted();
    }

    /**
     * Every company with an install of the app, in every client database.
     *
     * @return Collection<int, Organization>
     */
    public function companies(string $app): Collection
    {
        $ids = [];
        foreach ([null, ...$this->databases->names()] as $database) {
            $connection = $this->databases->connectionFor($database);
            if (! DB::connection($connection)->getSchemaBuilder()->hasTable('nocode_installs')) {
                continue;
            }
            foreach (DB::connection($connection)->table('nocode_installs')->where('app_key', $app)->pluck('organization_id') as $id) {
                $ids[(string) $id] = true;
            }
        }

        return Organization::query()->whereKey(array_keys($ids))->orderBy('id')->get();
    }

    /**
     * What would move, and what stops it.
     *
     * @return array{moved: bool, counts: array<string, int>, problems: list<string>}
     */
    public function preview(Organization $company, ModuleDefinition $definition): array
    {
        $app = (string) $definition->data['key'];
        if ($this->moved($company, $app)) {
            return ['moved' => true, 'counts' => [], 'problems' => []];
        }
        $db = $this->connection($company);
        $schema = $db->getSchemaBuilder();
        $problems = [];
        foreach ($this->tables($definition) as $table) {
            if (! $schema->hasTable($table)) {
                $problems[] = "The module's table \"{$table}\" is missing in this company's database: run php artisan migrate first.";
            } elseif ($db->table($table)->where('organization_id', $company->getKey())->exists()) {
                $problems[] = "The module's table \"{$table}\" already has rows for this company: nothing is moved over them.";
            }
        }
        $counts = [];
        foreach ($definition->entities() as $entity) {
            $rows = $this->records($db, $company, $app, $entity['name']);
            $counts[$entity['name']] = $rows->count();
            foreach ($rows as $row) {
                foreach ($this->gaps($entity, $row) as $gap) {
                    $problems[$gap] = $gap;
                }
            }
        }
        $counts['decisions'] = $definition->uses('approval') ? $this->scoped($db, 'nocode_decisions', $company, $app)->count() : 0;
        $counts['files'] = $definition->uses('attachments') ? $this->scoped($db, 'nocode_files', $company, $app)->count() : 0;

        return ['moved' => false, 'counts' => $counts, 'problems' => array_values($problems)];
    }

    /**
     * Moves one company's records, all or none, then switches its install off.
     *
     * @return array<string, int> how many of each moved
     */
    public function move(Organization $company, ModuleDefinition $definition, string $reason): array
    {
        $app = (string) $definition->data['key'];
        $db = $this->connection($company);
        $version = (int) StudioAppKey::query()->where('key', $app)->value('promoted_version');
        $run = function () use ($company, $definition, $reason, $app, $db, $version) {
            // Checked again inside the transaction: a move at the same time, or a change since the preview.
            $preview = $this->preview($company, $definition);
            if ($preview['moved']) {
                throw NoCodeException::alreadyMoved();
            }
            if ($preview['problems'] !== []) {
                throw NoCodeException::cannotMove($preview['problems']);
            }
            foreach ($definition->entities() as $entity) {
                $this->records($db, $company, $app, $entity['name'])->chunk(self::CHUNK)
                    ->each(fn (Collection $rows) => $db->table($entity['table'])->insert($rows->map(fn ($row) => $this->row($entity, $row))->all()));
            }
            if ($definition->uses('numbering')) {
                $sequences = $this->scoped($db, 'nocode_sequences', $company, $app)->get()->map(fn ($row) => [
                    'id' => (string) str()->ulid(), 'organization_id' => $row->organization_id, 'kind' => $row->entity, 'year' => $row->year, 'next' => $row->next,
                ]);
                if ($sequences->isNotEmpty()) {
                    $db->table("{$app}_sequences")->insert($sequences->all());
                }
            }
            if ($definition->uses('approval')) {
                $this->scoped($db, 'nocode_decisions', $company, $app)->orderBy('id')->get()->chunk(self::CHUNK)->each(fn (Collection $rows) => $db->table("{$app}_decisions")->insert($rows->map(fn ($row) => [
                    'id' => $row->id, 'organization_id' => $row->organization_id, 'entity' => $row->entity, 'record_id' => $row->record_id, 'step' => $row->step,
                    'outcome' => $row->outcome, 'from_status' => $row->from_status, 'to_status' => $row->to_status, 'note' => $row->note,
                    'decided_by' => $row->decided_by, 'created_at' => $row->created_at,
                ])->all()));
            }
            if ($definition->uses('attachments')) {
                // The stored files stay where they are (private disk); only their rows move.
                $this->scoped($db, 'nocode_files', $company, $app)->orderBy('id')->get()->chunk(self::CHUNK)->each(fn (Collection $rows) => $db->table("{$app}_attached_files")->insert($rows->map(fn ($row) => [
                    'id' => $row->id, 'organization_id' => $row->organization_id, 'entity' => $row->entity, 'record_id' => $row->record_id, 'title' => $row->title,
                    'file_path' => $row->file_path, 'mime' => $row->mime, 'size_bytes' => $row->size_bytes, 'uploaded_by' => $row->uploaded_by,
                    'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                ])->all()));
            }
            // System code with no tenant context: rows are written through the query builder, by the company's id.
            $installs = $db->table('nocode_installs')->where('organization_id', $company->getKey())->where('app_key', $app);
            $installs->clone()->where('is_active', true)->increment('version', 1, ['is_active' => false, 'updated_at' => now()]);
            $install = Install::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $company->getKey())->where('app_key', $app)->first();
            $db->table('nocode_moves')->insert([
                'id' => (string) str()->ulid(), 'organization_id' => $company->getKey(), 'app_key' => $app, 'app_version' => $version,
                'counts' => json_encode($preview['counts']), 'reason' => $reason, 'created_at' => now(),
            ]);
            $this->audit->record(action: 'nocode.records_moved', target: $install, new: ['app_key' => $app, 'app_version' => $version, ...$preview['counts']],
                reason: $reason, organizationId: $company->getKey(), partnerId: $company->partner_id);

            return $preview['counts'];
        };
        $connection = $this->databases->forOrganization($company);
        $counts = $connection === $this->databases->central()
            ? DB::transaction($run)
            : DB::connection($connection)->transaction(fn () => DB::transaction($run));
        RecordsMoved::dispatch($company->getKey(), $app, $version, $counts);

        return $counts;
    }

    public function moved(Organization $company, string $app): bool
    {
        return Move::inTenantOf($company)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $company->getKey())->where('app_key', $app)->exists();
    }

    /** @return list<string> the module's tables that receive rows */
    private function tables(ModuleDefinition $definition): array
    {
        $key = (string) $definition->data['key'];

        return [
            ...array_values(array_map(fn (array $entity) => $entity['table'], $definition->entities())),
            ...($definition->uses('numbering') ? ["{$key}_sequences"] : []),
            ...($definition->uses('approval') ? ["{$key}_decisions"] : []),
            ...($definition->uses('attachments') ? ["{$key}_attached_files"] : []),
        ];
    }

    /** @return Collection<int, object> */
    private function records(Connection $db, Organization $company, string $app, string $entity): Collection
    {
        return $this->scoped($db, 'nocode_records', $company, $app)->where('entity', $entity)->orderBy('id')->get();
    }

    private function scoped(Connection $db, string $table, Organization $company, string $app): Builder
    {
        return $db->table($table)->where('organization_id', $company->getKey())->where('app_key', $app);
    }

    /**
     * Values the module's table cannot do without (a field made required, or
     * numbering added, in a later version than the record was made with).
     *
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function gaps(array $entity, object $row): array
    {
        $data = json_decode((string) $row->data, true) ?: [];
        $gaps = [];
        foreach ($entity['fields'] as $name => $field) {
            if ($field['required'] && $field['type'] !== 'boolean' && ($data[$field['column']] ?? null) === null) {
                $gaps[] = "{$entity['name']}.{$name}: some records have no value, but the module needs one.";
            }
        }
        if ($entity['blocks']['numbering'] !== null && $row->number === null) {
            $gaps[] = "{$entity['name']}: some records have no number, but the module needs one.";
        }

        return $gaps;
    }

    /**
     * One record as the module's table holds it.
     *
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function row(array $entity, object $row): array
    {
        $data = json_decode((string) $row->data, true) ?: [];
        $out = [
            'id' => $row->id, 'organization_id' => $row->organization_id, 'unit_id' => $row->unit_id,
            'created_by' => $row->created_by, 'op_id' => $row->op_id, 'version' => $row->version,
            'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
        foreach ($entity['fields'] as $field) {
            $value = $data[$field['column']] ?? null;
            $out[$field['column']] = match ($field['type']) {
                'boolean' => (bool) ($value ?? false),
                'translatable' => $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE),
                default => $value,
            };
        }
        if (array_filter($entity['fields'], fn (array $field) => $field['type'] === 'money') !== []) {
            $out['currency'] = $row->currency;
        }
        if ($entity['blocks']['numbering'] !== null) {
            $out['number'] = $row->number;
        }
        if (($workflow = $entity['blocks']['workflow']) !== null) {
            $out['status'] = $row->status ?? $workflow['start'];
        }
        if ($entity['blocks']['approval'] !== null) {
            $out['submitted_by'] = $row->submitted_by;
        }
        if (($ledger = $entity['blocks']['ledger_posting']) !== null) {
            $out['journal_id'] = $row->journal_id;
            if ($ledger['reverse_on'] !== null) {
                $out['reversal_journal_id'] = $row->reversal_journal_id;
            }
        }

        return $out;
    }

    private function connection(Organization $company): Connection
    {
        return DB::connection($this->databases->forOrganization($company));
    }
}
