<?php

namespace Modules\DealerNetwork\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Models\Channel;
use Modules\DealerNetwork\Models\Level;
use Modules\DealerNetwork\Models\Territory;
use Modules\DealerNetwork\Models\Tier;

/**
 * A company's territory levels, dealer tiers and outlet channels. Ready-made
 * lists come from preset files (database/data/presets/*.php: distribution,
 * vehicle_dealer, generic); a new industry or country is a new file. Codes
 * are unique per company; tiers and channels are switched off, never
 * removed. Levels are added at the bottom of the tree; the deepest level
 * is removed only while no territory uses it.
 */
class Setup
{
    public const KINDS = ['level' => Level::class, 'tier' => Tier::class, 'channel' => Channel::class];

    public const TIER_KINDS = ['primary', 'secondary'];

    public function __construct(private Network $network, private AuditLogger $audit) {}

    /** @return Collection<int, Level> */
    public function levels(Organization $company): Collection
    {
        return $this->network->query(Level::class, $company)->orderBy('depth')->get();
    }

    /** @return Collection<int, Tier> */
    public function tiers(Organization $company, bool $activeOnly = false): Collection
    {
        return $this->network->query(Tier::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('code')->get();
    }

    /** @return Collection<int, Channel> */
    public function channels(Organization $company, bool $activeOnly = false): Collection
    {
        return $this->network->query(Channel::class, $company)->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('code')->get();
    }

    /**
     * A level, tier or channel: new, or changed from the version the person saw.
     * A tier's kind (primary / secondary) is set when it is made.
     *
     * @param  'level'|'tier'|'channel'  $kind
     * @param  array<string, mixed>  $data  Validated by SetupItemRequest.
     */
    public function save(Organization $company, string $kind, ?Model $item, array $data, User $actor): Model
    {
        $class = self::KINDS[$kind];
        $fields = $kind === 'level' ? ['code'] : ['code', 'sort_order', 'is_active'];

        return $this->network->transaction($company, function () use ($company, $kind, $class, $fields, $item, $data, $actor) {
            $old = [];
            if ($item !== null) {
                $item = $this->network->locked($company, $item, (int) $data['base_version']);
                $old = $this->values($item);
                $item->fill(array_intersect_key($data, array_flip($fields)));
                $item->version++;
            } else {
                $item = new $class(['organization_id' => $company->getKey(), ...array_intersect_key($data, array_flip($fields))]);
                if ($kind === 'level') {
                    $item->depth = (int) $this->network->query(Level::class, $company)->max('depth') + 1;
                    if ($item->depth > 8) {
                        throw ValidationException::withMessages(['code' => __('dealer_network::dealer_network.validation.too_many_levels')]);
                    }
                }
                if ($kind === 'tier') {
                    $item->kind = $data['kind'];
                }
            }
            $item->code = mb_strtolower(trim($item->code));
            if (isset($data['name'])) {
                $item->putTexts('name', $data['name']);
            }
            if ($this->network->query($class, $company)->where('code', $item->code)
                ->when($item->exists, fn ($query) => $query->whereKeyNot($item->getKey()))->exists()) {
                throw ValidationException::withMessages(['code' => __('dealer_network::dealer_network.validation.code_used')]);
            }
            $item->save();
            $this->audit->record("dealer_network.{$kind}_".($old === [] ? 'created' : 'updated'), $item,
                old: $old, new: $this->values($item), actor: $actor, organizationId: $company->getKey());

            return $item;
        });
    }

    /** The deepest level, while no territory sits on it. */
    public function removeLevel(Organization $company, Level $level, int $baseVersion, User $actor): void
    {
        $this->network->transaction($company, function () use ($company, $level, $baseVersion, $actor) {
            $level = $this->network->locked($company, $level, $baseVersion);
            $deepest = (int) $this->network->query(Level::class, $company)->max('depth');
            if ($level->depth !== $deepest || $this->network->query(Territory::class, $company)->where('level_id', $level->getKey())->exists()) {
                throw DealerNetworkException::levelInUse();
            }
            $old = $this->values($level);
            $level->delete();
            $this->audit->record('dealer_network.level_removed', $level, old: $old, actor: $actor, organizationId: $company->getKey());
        });
    }

    /**
     * The ready-made lists, without their items.
     *
     * @return list<array{key: string, name: array<string, string>, description: array<string, string>, levels: int, tiers: int, channels: int}>
     */
    public function presets(): array
    {
        return collect(glob($this->presetDir().'/*.php') ?: [])->map(function (string $file) {
            $preset = require $file;

            return ['key' => $preset['key'], 'name' => $preset['name'], 'description' => $preset['description'],
                'levels' => count($preset['levels']), 'tiers' => count($preset['tiers']), 'channels' => count($preset['channels'])];
        })->sortBy('key')->values()->all();
    }

    /**
     * A preset's levels (only when the company has none yet), and the tiers
     * and channels it does not have yet (by code); its own stay.
     *
     * @return array{levels: int, tiers: int, channels: int}
     */
    public function apply(Organization $company, string $key, User $actor): array
    {
        $file = $this->presetDir()."/{$key}.php";
        if (preg_match('/^[a-z][a-z0-9_]{0,30}$/', $key) !== 1 || ! is_file($file)) {
            throw DealerNetworkException::notFound('preset');
        }
        $preset = require $file;
        $made = ['levels' => 0, 'tiers' => 0, 'channels' => 0];
        $this->network->transaction($company, function () use ($company, $preset, $actor, &$made) {
            if (! $this->network->query(Level::class, $company)->exists()) {
                foreach ($preset['levels'] as $entry) {
                    $this->save($company, 'level', null, $entry, $actor);
                    $made['levels']++;
                }
            }
            foreach (['tier' => 'tiers', 'channel' => 'channels'] as $kind => $list) {
                $next = (int) $this->network->query(self::KINDS[$kind], $company)->max('sort_order');
                foreach ($preset[$list] as $entry) {
                    if (! $this->network->query(self::KINDS[$kind], $company)->where('code', $entry['code'])->exists()) {
                        $this->save($company, $kind, null, [...$entry, 'sort_order' => $next += 10], $actor);
                        $made[$list]++;
                    }
                }
            }
        });
        $this->audit->record('dealer_network.preset_applied', $company, new: ['preset' => $key, ...$made], actor: $actor, organizationId: $company->getKey());

        return $made;
    }

    private function presetDir(): string
    {
        return dirname(__DIR__, 2).'/database/data/presets';
    }

    /** @return array<string, mixed> */
    private function values(Model $item): array
    {
        return [...$item->only(['code', 'depth', 'kind', 'sort_order', 'is_active']), 'name' => $item->texts('name')];
    }
}
