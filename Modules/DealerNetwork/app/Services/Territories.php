<?php

namespace Modules\DealerNetwork\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Models\Level;
use Modules\DealerNetwork\Models\Territory;

/**
 * The sales territory tree of a company. A top-level territory has no
 * parent; every other one sits exactly one level below its parent, so the
 * tree can never loop. Moving a territory keeps its level. Switched off,
 * never removed (dealers keep pointing at it).
 */
class Territories
{
    public function __construct(private Network $network, private AuditLogger $audit) {}

    /** @return Collection<int, Territory> */
    public function all(Organization $company): Collection
    {
        return $this->network->query(Territory::class, $company)->orderBy('code')->get();
    }

    public function find(Organization $company, string $id): Territory
    {
        return $this->network->query(Territory::class, $company)->whereKey($id)->first() ?? throw DealerNetworkException::notFound('territory');
    }

    /**
     * The territories given and everything below them.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function withDescendants(Organization $company, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $children = $this->network->query(Territory::class, $company)->get(['id', 'parent_id'])->groupBy('parent_id');
        $found = [];
        $queue = $ids;
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($found[$id])) {
                continue;
            }
            $found[$id] = true;
            foreach ($children[$id] ?? [] as $child) {
                $queue[] = (string) $child->id;
            }
        }

        return array_map('strval', array_keys($found));
    }

    /** @param  array<string, mixed>  $data  Validated by TerritoryRequest. */
    public function save(Organization $company, ?Territory $territory, array $data, User $actor): Territory
    {
        return $this->network->transaction($company, function () use ($company, $territory, $data, $actor) {
            $old = [];
            if ($territory !== null) {
                $territory = $this->network->locked($company, $territory, (int) $data['base_version']);
                $old = $this->values($territory);
                $territory->fill(array_intersect_key($data, array_flip(['code', 'is_active'])));
                if (array_key_exists('parent_id', $data)) {
                    $territory->parent_id = $data['parent_id'];
                }
                $territory->version++;
            } else {
                $level = $this->network->query(Level::class, $company)->whereKey($data['level_id'])->first() ?? throw DealerNetworkException::notFound('level');
                $territory = new Territory(['organization_id' => $company->getKey(), 'level_id' => $level->getKey(), 'parent_id' => $data['parent_id'] ?? null, 'code' => $data['code']]);
            }
            $this->checkPlace($company, $territory);
            $territory->code = mb_strtoupper(trim($territory->code));
            $territory->updated_by = $actor->getKey();
            if (isset($data['name'])) {
                $territory->putTexts('name', $data['name']);
            }
            if ($this->network->query(Territory::class, $company)->where('code', $territory->code)
                ->when($territory->exists, fn ($query) => $query->whereKeyNot($territory->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('dealer_network::dealer_network.validation.code_used')]);
            }
            $territory->save();
            $this->audit->record('dealer_network.territory_'.($old === [] ? 'created' : 'updated'), $territory,
                old: $old, new: $this->values($territory), actor: $actor, organizationId: $company->getKey());

            return $territory;
        });
    }

    /** A top-level territory has no parent; any other one's parent is active and one level up. */
    private function checkPlace(Organization $company, Territory $territory): void
    {
        $level = $this->network->query(Level::class, $company)->whereKey($territory->level_id)->firstOrFail();
        if ($level->depth === 1) {
            if ($territory->parent_id !== null) {
                throw DealerNetworkException::wrongLevel();
            }

            return;
        }
        if ($territory->parent_id === null) {
            throw DealerNetworkException::wrongLevel();
        }
        $parent = $this->network->query(Territory::class, $company)->whereKey($territory->parent_id)->first() ?? throw DealerNetworkException::notFound('territory');
        $parentLevel = $this->network->query(Level::class, $company)->whereKey($parent->level_id)->firstOrFail();
        if ($parentLevel->depth !== $level->depth - 1) {
            throw DealerNetworkException::wrongLevel();
        }
        if (! $parent->is_active) {
            throw DealerNetworkException::inactive($parent->code);
        }
    }

    /** @return array<string, mixed> */
    private function values(Territory $territory): array
    {
        return [...$territory->only(['level_id', 'parent_id', 'code', 'is_active']), 'name' => $territory->texts('name')];
    }
}
