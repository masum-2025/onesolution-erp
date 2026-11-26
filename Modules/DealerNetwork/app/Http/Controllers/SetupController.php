<?php

namespace Modules\DealerNetwork\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Http\Controllers\Concerns\FindsDealers;
use Modules\DealerNetwork\Http\DealerNetworkPresenter;
use Modules\DealerNetwork\Http\Requests\AssignmentRequest;
use Modules\DealerNetwork\Http\Requests\SetupItemRequest;
use Modules\DealerNetwork\Http\Requests\TerritoryRequest;
use Modules\DealerNetwork\Models\Assignment;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\DealerFile;
use Modules\DealerNetwork\Models\Level;
use Modules\DealerNetwork\Models\Territory;
use Modules\DealerNetwork\Services\Coverage;
use Modules\DealerNetwork\Services\DealerFiles;
use Modules\DealerNetwork\Services\Dealers;
use Modules\DealerNetwork\Services\Network;
use Modules\DealerNetwork\Services\Setup;
use Modules\DealerNetwork\Services\Territories;

/**
 * Dealer network setup of the company: territory levels, tiers, channels,
 * ready-made lists, the territory tree and who looks after which
 * territory (read: dealer_network.view at the unit; changed:
 * dealer_network.manage at the company), and what the forms need.
 */
class SetupController extends Controller
{
    use FindsDealers;

    private const KINDS = ['levels' => 'level', 'tiers' => 'tier', 'channels' => 'channel'];

    public function __construct(
        private Network $network,
        private Setup $setup,
        private Territories $territories,
        private Coverage $coverage,
        private DealerNetworkPresenter $presenter,
    ) {}

    /** Levels, active tiers and channels, the territories the person sees, registration fields and file rules. */
    public function lookups(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.view', $unit);
        $visible = $this->coverage->visibleTerritories($unit, $company, $request->user());

        return response()->json(['data' => [
            'levels' => $this->setup->levels($company)->map(fn ($item) => $this->presenter->item($item))->values(),
            'tiers' => $this->setup->tiers($company, true)->map(fn ($item) => $this->presenter->item($item))->values(),
            'channels' => $this->setup->channels($company, true)->map(fn ($item) => $this->presenter->item($item))->values(),
            'territories' => $this->territories->all($company)->filter(fn (Territory $territory) => $territory->is_active && ($visible === null || in_array($territory->getKey(), $visible, true)))
                ->map(fn (Territory $territory) => $this->presenter->territory($territory))->values(),
            'all_territories' => $visible === null,
            'statuses' => Dealer::STATUSES,
            'steps' => Dealers::STEPS,
            'address_keys' => Dealers::ADDRESS_KEYS,
            'registration_fields' => array_values((array) $this->network->rule('registration_fields', $unit)),
            'file_kinds' => DealerFile::KINDS,
            'file_types' => array_keys(DealerFiles::TYPES),
            'file_max_kb' => (int) $this->network->rule('file_max_kb', $unit),
            'require_kyc_before_approval' => (bool) $this->network->rule('require_kyc_before_approval', $unit),
        ]]);
    }

    /** Every level, tier and channel (on or off). */
    public function index(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.view', $unit);

        return response()->json(['data' => [
            'levels' => $this->setup->levels($company)->map(fn ($item) => $this->presenter->item($item))->values(),
            'tiers' => $this->setup->tiers($company)->map(fn ($item) => $this->presenter->item($item))->values(),
            'channels' => $this->setup->channels($company)->map(fn ($item) => $this->presenter->item($item))->values(),
        ]]);
    }

    public function presets(string $organization): JsonResponse
    {
        [$unit] = $this->workplace($organization);
        Gate::authorize('dealer_network.view', $unit);

        return response()->json(['data' => $this->setup->presets()]);
    }

    public function applyPreset(Request $request, string $organization, string $key): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);

        return response()->json(['data' => $this->setup->apply($company, $key, $request->user())]);
    }

    public function storeItem(SetupItemRequest $request, string $organization, string $kind): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);
        $type = self::KINDS[$kind] ?? throw DealerNetworkException::unknownStep();

        return response()->json(['data' => $this->presenter->item($this->setup->save($company, $type, null, $request->validated(), $request->user()))], 201);
    }

    public function updateItem(SetupItemRequest $request, string $organization, string $kind, string $item): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);
        $type = self::KINDS[$kind] ?? throw DealerNetworkException::unknownStep();
        $found = $this->network->query(Setup::KINDS[$type], $company)->whereKey($item)->first() ?? throw DealerNetworkException::notFound($type);

        return response()->json(['data' => $this->presenter->item($this->setup->save($company, $type, $found, $request->validated(), $request->user()))]);
    }

    public function destroyLevel(SetupItemRequest $request, string $organization, string $kind, string $item): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);
        if ($kind !== 'levels') {
            throw DealerNetworkException::unknownStep();
        }
        $found = $this->network->query(Level::class, $company)->whereKey($item)->first() ?? throw DealerNetworkException::notFound('level');
        $this->setup->removeLevel($company, $found, (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    /** The whole tree (on and off), for setup and pickers. */
    public function territories(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.view', $unit);

        return response()->json(['data' => $this->territories->all($company)->map(fn (Territory $territory) => $this->presenter->territory($territory))->values()]);
    }

    public function storeTerritory(TerritoryRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);

        return response()->json(['data' => $this->presenter->territory($this->territories->save($company, null, $request->validated(), $request->user()))], 201);
    }

    public function updateTerritory(TerritoryRequest $request, string $organization, string $territory): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);
        $found = $this->territories->find($company, $territory);

        return response()->json(['data' => $this->presenter->territory($this->territories->save($company, $found, $request->validated(), $request->user()))]);
    }

    /** Who looks after which territory, and the staff that can be put on one. */
    public function assignments(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);
        $query = $request->validate(['territory_id' => ['nullable', 'string', 'size:26']]);
        $rows = $this->coverage->assignments($company, $query['territory_id'] ?? null);
        $staff = $this->coverage->staffIds($company);
        $names = $this->presenter->userNames([...$staff, ...$rows->pluck('user_id')->all()]);

        return response()->json(['data' => [
            'assignments' => $rows->map(fn (Assignment $row) => $this->presenter->assignment($row, $names))->values(),
            'staff' => collect($staff)->map(fn (string $id) => ['id' => $id, 'name' => $names[$id] ?? null])->sortBy('name')->values(),
        ]]);
    }

    public function storeAssignment(AssignmentRequest $request, string $organization): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);
        $territory = $this->territories->find($company, $request->validated('territory_id'));
        $row = $this->coverage->assign($company, $request->validated('user_id'), $territory, $request->user());

        return response()->json(['data' => $this->presenter->assignment($row, $this->presenter->userNames([$row->user_id]))], 201);
    }

    public function destroyAssignment(Request $request, string $organization, string $assignment): JsonResponse
    {
        [, $company] = $this->workplace($organization);
        Gate::authorize('dealer_network.manage', $company);
        $found = $this->network->query(Assignment::class, $company)->whereKey($assignment)->first() ?? throw DealerNetworkException::notFound('assignment');
        /** @var User $actor */
        $actor = $request->user();
        $this->coverage->unassign($company, $found, $actor);

        return response()->json(null, 204);
    }
}
