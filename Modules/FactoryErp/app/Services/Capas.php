<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Enums\MembershipStatus;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\OrganizationMembership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Events\CapaClosed;
use Modules\FactoryErp\Events\CapaOpened;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Capa;
use Modules\FactoryErp\Models\IncomingInspection;
use Modules\FactoryErp\Models\InlineCheck;
use Modules\FactoryErp\Models\Inspection;
use Modules\FactoryErp\Models\Sequence;

/**
 * Corrective and preventive actions (CAPA): a quality problem, its root
 * cause, the fix (corrective) and how it is kept from coming back
 * (preventive), with an owner and a due day.
 *
 * - Opened by QC by hand, or from a failure: a failed incoming lot, a
 *   failed final inspection, or two reds in a row on one operator at
 *   inline checks. Rule factory_erp.capa_on_fail: off (nothing), suggest
 *   (the screen offers to open one, filled in) or auto (opened at once,
 *   owned by whoever wrote the check). One CAPA per problem.
 * - open → done (root cause and fix written) → closed by a manager who is
 *   not the owner (maker-checker); cancelled with a reason. Audited.
 * - Due by rule factory_erp.capa_due_days; open ones past due are overdue
 *   (the bell, the QC page).
 */
class Capas
{
    public function __construct(
        private Floor $floor,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Validated by CapaRequest.
     */
    public function open(Organization $company, Organization $unit, array $data, User $actor): Capa
    {
        if (($data['op_id'] ?? null) !== null) {
            $done = $this->floor->query(Capa::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        $kind = $data['source_kind'] ?? 'manual';
        $sourceId = $kind === 'manual' ? null : (string) $data['source_id'];
        $sourceUnit = $sourceId === null ? $unit->getKey() : $this->sourceUnit($company, $unit, $kind, $sourceId);
        $this->assertMember($company, (string) $data['owner_id']);
        $today = $this->floor->today($company);
        $due = isset($data['due_on']) ? CarbonImmutable::parse($data['due_on'], 'UTC')
            : $today->addDays((int) $this->rules->get('factory_erp.capa_due_days', $this->contexts->forOrganization($unit)));
        if ($due->lessThan($today)) {
            throw ValidationException::withMessages(['due_on' => __('factory_erp::factory.validation.capa_due_past')]);
        }

        return $this->floor->transaction($company, function () use ($company, $unit, $kind, $sourceId, $sourceUnit, $data, $due, $actor) {
            if ($sourceId !== null) {
                $existing = $this->forSource($company, $kind, $sourceId);
                if ($existing !== null) {
                    throw FactoryException::capaExists($existing->getKey(), $existing->number);
                }
            }
            $capa = $this->floor->query(Capa::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $sourceUnit, 'number' => $this->number($company, $unit),
                'source_kind' => $kind, 'source_id' => $sourceId, 'title' => trim((string) $data['title']), 'problem' => trim((string) $data['problem']),
                'root_cause' => $data['root_cause'] ?? null, 'corrective' => $data['corrective'] ?? null, 'preventive' => $data['preventive'] ?? null,
                'owner_id' => $data['owner_id'], 'due_on' => $due->toDateString(), 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $this->audit->record('factory_erp.capa_opened', $capa, new: ['number' => $capa->number, 'source' => $kind, 'owner' => $capa->owner_id, 'due_on' => $capa->due_on->toDateString()],
                actor: $actor, organizationId: $company->getKey());
            CapaOpened::dispatch($company->getKey(), $capa->getKey(), $kind, $sourceId);

            return $capa;
        });
    }

    /**
     * Change an open CAPA (title, problem, cause, fix, owner, due day).
     *
     * @param  array<string, mixed>  $data  Validated by CapaRequest.
     */
    public function update(Organization $company, Capa $capa, array $data, User $actor): Capa
    {
        if (isset($data['owner_id'])) {
            $this->assertMember($company, (string) $data['owner_id']);
        }
        if (isset($data['due_on']) && $data['due_on'] < $this->floor->today($company)->toDateString()) {
            throw ValidationException::withMessages(['due_on' => __('factory_erp::factory.validation.capa_due_past')]);
        }

        return $this->floor->transaction($company, function () use ($company, $capa, $data, $actor) {
            $capa = $this->locked($company, $capa, (int) $data['base_version']);
            if ($capa->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            $old = $capa->only(['owner_id', 'due_on']);
            $capa->fill(array_intersect_key($data, array_flip(['title', 'problem', 'root_cause', 'corrective', 'preventive', 'owner_id', 'due_on'])));
            $capa->version++;
            $capa->save();
            if ($capa->wasChanged(['owner_id', 'due_on'])) {
                $this->audit->record('factory_erp.capa_changed', $capa, old: ['owner' => $old['owner_id'], 'due_on' => $old['due_on']?->toDateString()],
                    new: ['owner' => $capa->owner_id, 'due_on' => $capa->due_on->toDateString()], actor: $actor, organizationId: $company->getKey());
            }

            return $capa;
        });
    }

    /**
     * The fix is in: root cause and corrective action must be written (here or before).
     *
     * @param  array<string, mixed>  $data  root_cause, corrective, preventive (optional).
     */
    public function done(Organization $company, Capa $capa, int $baseVersion, array $data, User $actor): Capa
    {
        return $this->floor->transaction($company, function () use ($company, $capa, $baseVersion, $data, $actor) {
            $capa = $this->locked($company, $capa, $baseVersion);
            if ($capa->status !== 'open') {
                throw FactoryException::wrongStatus();
            }
            $capa->fill(array_intersect_key(array_filter($data, fn ($value) => $value !== null), array_flip(['root_cause', 'corrective', 'preventive'])));
            $missing = array_filter(['root_cause', 'corrective'], fn (string $field) => trim((string) $capa->{$field}) === '');
            if ($missing !== []) {
                throw ValidationException::withMessages(array_fill_keys($missing, __('factory_erp::factory.validation.capa_needs_fix')));
            }
            $capa->forceFill(['status' => 'done', 'done_at' => now(), 'done_by' => $actor->getKey(), 'version' => $capa->version + 1])->save();
            $this->audit->record('factory_erp.capa_done', $capa, old: ['status' => 'open'], new: ['status' => 'done'], actor: $actor, organizationId: $company->getKey());

            return $capa;
        });
    }

    /** A manager checks the fix and closes it; never the owner. */
    public function close(Organization $company, Capa $capa, int $baseVersion, ?string $note, User $actor): Capa
    {
        return $this->floor->transaction($company, function () use ($company, $capa, $baseVersion, $note, $actor) {
            $capa = $this->locked($company, $capa, $baseVersion);
            if ($capa->status !== 'done') {
                throw FactoryException::wrongStatus();
            }
            if ($capa->owner_id === $actor->getKey()) {
                throw FactoryException::capaOwnerCannotClose();
            }
            $capa->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $actor->getKey(), 'close_note' => $note, 'version' => $capa->version + 1])->save();
            $this->audit->record('factory_erp.capa_closed', $capa, old: ['status' => 'done'], new: ['status' => 'closed', 'note' => $note], actor: $actor, organizationId: $company->getKey());
            CapaClosed::dispatch($company->getKey(), $capa->getKey(), $capa->source_kind, $capa->source_id);

            return $capa;
        });
    }

    /** The fix did not hold: back to open with the manager's note. */
    public function reopen(Organization $company, Capa $capa, int $baseVersion, string $note, User $actor): Capa
    {
        return $this->floor->transaction($company, function () use ($company, $capa, $baseVersion, $note, $actor) {
            $capa = $this->locked($company, $capa, $baseVersion);
            if ($capa->status !== 'done') {
                throw FactoryException::wrongStatus();
            }
            $capa->forceFill(['status' => 'open', 'done_at' => null, 'done_by' => null, 'close_note' => $note, 'version' => $capa->version + 1])->save();
            $this->audit->record('factory_erp.capa_reopened', $capa, old: ['status' => 'done'], new: ['status' => 'open'], reason: $note, actor: $actor, organizationId: $company->getKey());

            return $capa;
        });
    }

    public function cancel(Organization $company, Capa $capa, int $baseVersion, string $reason, User $actor): Capa
    {
        return $this->floor->transaction($company, function () use ($company, $capa, $baseVersion, $reason, $actor) {
            $capa = $this->locked($company, $capa, $baseVersion);
            if (! in_array($capa->status, ['open', 'done'], true)) {
                throw FactoryException::wrongStatus();
            }
            $old = $capa->status;
            $capa->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason, 'version' => $capa->version + 1])->save();
            $this->audit->record('factory_erp.capa_cancelled', $capa, old: ['status' => $old], new: ['status' => 'cancelled'], reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $capa;
        });
    }

    /**
     * @param  list<string>  $units
     * @param  array{status?: string|null, source_kind?: string|null, owner_id?: string|null}  $filters  status may be "overdue".
     * @return Collection<int, Capa>
     */
    public function list(Organization $company, array $units, array $filters): Collection
    {
        $today = $this->floor->today($company)->toDateString();
        $status = $filters['status'] ?? null;

        $base = fn () => $this->floor->query(Capa::class, $company)->whereIn('unit_id', $units)
            ->when($status === 'overdue', fn ($query) => $query->where('status', 'open')->where('due_on', '<', $today))
            ->when($status !== null && $status !== 'overdue', fn ($query) => $query->where('status', $status))
            ->when(isset($filters['source_kind']), fn ($query) => $query->where('source_kind', $filters['source_kind']))
            ->when(isset($filters['owner_id']), fn ($query) => $query->where('owner_id', $filters['owner_id']))
            ->orderBy('due_on')->orderByDesc('id');

        // Open first, then done, then the rest — one portable query per bucket, 500 rows in all.
        $rows = new \Illuminate\Database\Eloquent\Collection;
        foreach ([fn ($q) => $q->where('status', 'open'), fn ($q) => $q->where('status', 'done'), fn ($q) => $q->whereNotIn('status', ['open', 'done'])] as $bucket) {
            if ($rows->count() >= 500) {
                break;
            }
            $rows = $rows->concat($bucket($base())->limit(500 - $rows->count())->get());
        }

        return $rows->values();
    }

    /** @param  list<string>  $units */
    public function overdueCount(Organization $company, array $units): int
    {
        return $this->floor->query(Capa::class, $company)->whereIn('unit_id', $units)->where('status', 'open')
            ->where('due_on', '<', $this->floor->today($company)->toDateString())->count();
    }

    public function overdue(Capa $capa, CarbonImmutable $today): bool
    {
        return $capa->status === 'open' && $capa->due_on->lessThan($today);
    }

    /** The problem's CAPA that is not cancelled, if any. */
    public function forSource(Organization $company, string $kind, string $sourceId): ?Capa
    {
        return $this->floor->query(Capa::class, $company)->where('source_kind', $kind)->where('source_id', $sourceId)->where('status', '!=', 'cancelled')->first();
    }

    /**
     * What to do after a failure, for the screen: null (rule off, or no
     * failure), or the mode and the CAPA already there (auto, or opened before).
     *
     * @return array{mode: string, capa_id: string|null, number: string|null}|null
     */
    public function hint(Organization $company, Organization $unit, string $kind, string $sourceId, bool $failed): ?array
    {
        $mode = (string) $this->rules->get('factory_erp.capa_on_fail', $this->contexts->forOrganization($unit));
        if (! $failed || $mode === 'off') {
            return null;
        }
        $capa = $this->forSource($company, $kind, $sourceId);

        return ['mode' => $mode, 'capa_id' => $capa?->getKey(), 'number' => $capa?->number];
    }

    /**
     * Opens a CAPA at once for a failure when the rule says auto (owned by
     * whoever wrote the check); nothing otherwise or when one is there.
     */
    public function afterFailure(Organization $company, Organization $unit, string $kind, string $sourceId, string $title, string $problem, User $actor): ?Capa
    {
        if ((string) $this->rules->get('factory_erp.capa_on_fail', $this->contexts->forOrganization($unit)) !== 'auto' || $this->forSource($company, $kind, $sourceId) !== null) {
            return null;
        }

        return $this->open($company, $unit, ['source_kind' => $kind, 'source_id' => $sourceId, 'title' => mb_substr($title, 0, 160), 'problem' => $problem, 'owner_id' => $actor->getKey()], $actor);
    }

    /**
     * Active members of the company (owners to pick), by name.
     *
     * @return list<array{id: string, name: string}>
     */
    public function people(Organization $company): array
    {
        $ids = OrganizationMembership::query()->whereIn('organization_id', $this->floor->subtreeIds($company))->where('status', MembershipStatus::Active)->pluck('user_id')->unique()->all();

        return User::query()->whereKey($ids)->orderBy('name')->get(['id', 'name'])->map(fn (User $user) => ['id' => $user->getKey(), 'name' => $user->name])->values()->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function names(array $ids): array
    {
        return User::query()->whereKey(array_values(array_unique(array_filter($ids))))->pluck('name', 'id')->all();
    }

    private function assertMember(Organization $company, string $userId): void
    {
        $member = OrganizationMembership::query()->where('user_id', $userId)->whereIn('organization_id', $this->floor->subtreeIds($company))
            ->where('status', MembershipStatus::Active)->exists();
        if (! $member) {
            throw ValidationException::withMessages(['owner_id' => __('factory_erp::factory.validation.capa_owner')]);
        }
    }

    /** The unit of the problem's record, which must be at the units the actor works in. */
    private function sourceUnit(Organization $company, Organization $unit, string $kind, string $sourceId): string
    {
        $model = ['incoming' => IncomingInspection::class, 'inline' => InlineCheck::class, 'inspection' => Inspection::class][$kind];
        $found = $this->floor->query($model, $company)->whereKey($sourceId)->whereIn('unit_id', $this->floor->subtreeIds($unit))->value('unit_id');

        return $found ?? throw FactoryException::notFound('capa_source');
    }

    private function locked(Organization $company, Capa $capa, int $baseVersion): Capa
    {
        $capa = $this->floor->query(Capa::class, $company)->whereKey($capa->getKey())->lockForUpdate()->firstOrFail();
        if ($capa->version !== $baseVersion) {
            throw FactoryException::versionConflict(['version' => $capa->version]);
        }

        return $capa;
    }

    private function number(Organization $company, Organization $unit): string
    {
        $year = (int) $this->floor->today($company)->format('Y');
        $sequence = $this->floor->query(Sequence::class, $company)->where('kind', 'capa')->where('year', $year)->lockForUpdate()->first()
            ?? new Sequence(['organization_id' => $company->getKey(), 'kind' => 'capa', 'year' => $year, 'next' => 1]);
        $number = $sequence->next;
        $sequence->next = $number + 1;
        $sequence->save();

        return sprintf('%s-%d-%05d', (string) $this->rules->get('factory_erp.capa_prefix', $this->contexts->forOrganization($unit)), $year, $number);
    }
}
