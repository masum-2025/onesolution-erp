<?php

namespace App\Platform\Studio\Http;

use App\Http\Controllers\Controller;
use App\Platform\Billing\Http\Requests\EmptyRequest;
use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Modules\Generator\ModuleGenerator;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Partners\Http\Controllers\Concerns\PartnerConsole;
use App\Platform\Studio\Exceptions\StudioException;
use App\Platform\Studio\Http\Requests\CreateBlueprintRequest;
use App\Platform\Studio\Http\Requests\DraftBlueprintRequest;
use App\Platform\Studio\Http\Requests\ExportPackageRequest;
use App\Platform\Studio\Http\Requests\ImportPackageRequest;
use App\Platform\Studio\Http\Requests\InspectPackageRequest;
use App\Platform\Studio\Http\Requests\SaveBlueprintRequest;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Studio\Services\BlueprintDrafter;
use App\Platform\Studio\Services\Blueprints;
use App\Platform\Studio\Services\Packages;
use App\Platform\Studio\Services\StudioAccess;
use App\Platform\Studio\Services\TemplateCatalog;
use App\Platform\Studio\Services\Workbench;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Partner console: the module Studio (VB-3a): the house partner's owners,
 * and since VB-6c the owners of partners whose agreement has it (no code,
 * no module read back, no AI draft for them). Blueprints are saved, checked,
 * summed up, mapped among the modules and downloaded anywhere; code is made
 * from them only on a developer machine. The partner comes from the context.
 */
class StudioController extends Controller
{
    use PartnerConsole;

    public function __construct(private Blueprints $blueprints, private Workbench $workbench) {}

    /** What the editor offers: field types, blocks, icons, the modules a blueprint may need. */
    public function catalogue(ModuleRegistry $registry, ModuleGenerator $generator): JsonResponse
    {
        $this->guard();
        $modules = [];
        $sectors = [];
        foreach ($registry->all() as $key => $module) {
            $modules[] = ['key' => $key, 'name' => ['en' => $module->label('en'), 'bn' => $module->label('bn')], 'requires' => $module->requires, 'events' => array_values($module->events)];
            array_push($sectors, ...$module->sectors);
        }

        return response()->json(['data' => [
            'field_types' => ModuleDefinition::TYPES,
            'blocks' => ModuleDefinition::BLOCKS,
            'account_types' => ModuleDefinition::ACCOUNT_TYPES,
            'rule_types' => ['integer', 'boolean', 'string', 'enum'],
            'icons' => $generator->icons(),
            'modules' => $modules,
            'sectors' => array_values(array_diff(array_unique($sectors), ['*'])),
            'can_generate' => $this->canGenerate(),
            // VB-6c: a partner's Studio makes no code, reads no code module back and has no AI draft.
            'is_house' => (bool) $this->partner()->is_house,
        ]]);
    }

    public function index(): JsonResponse
    {
        $this->guard();
        $drafts = StudioBlueprint::query()->where('partner_id', $this->partner()->getKey())->orderByDesc('updated_at')->get();

        return response()->json(['data' => $drafts->map(fn (StudioBlueprint $draft) => [
            'id' => $draft->id,
            'key' => $draft->key,
            'name' => $draft->name,
            'version' => $draft->version,
            'entities' => count((array) ($draft->blueprint['entities'] ?? [])),
            'generated_at' => $draft->generated_at?->toIso8601String(),
            'updated_at' => $draft->updated_at?->toIso8601String(),
        ])->values()]);
    }

    /** VB-6a: the sector templates a new blueprint may start from. */
    public function templates(TemplateCatalog $templates): JsonResponse
    {
        $this->guard();
        $list = $templates->all();
        $sectors = [];
        foreach (array_unique(array_merge(...array_column($list, 'sectors') ?: [[]])) as $sector) {
            if ($sector !== '*') {
                $sectors[$sector] = ['en' => __("packaging.sectors.{$sector}.name", [], 'en'), 'bn' => __("packaging.sectors.{$sector}.name", [], 'bn')];
            }
        }
        ksort($sectors);

        return response()->json(['data' => $list, 'sectors' => $sectors]);
    }

    public function store(CreateBlueprintRequest $request, TemplateCatalog $templates): JsonResponse
    {
        $data = $request->validated();
        $this->guard(houseOnly: isset($data['from_module']));
        $draft = match (true) {
            isset($data['from_template']) => $this->blueprints->fromTemplate(
                $this->partner(), $request->user(), $data['from_template'],
                $templates->blueprint($data['from_template']) ?? throw StudioException::unknownTemplate(),
            ),
            isset($data['from_module']) => $this->blueprints->import($this->partner(), $request->user(), $data['from_module']),
            isset($data['blueprint']) => $this->blueprints->create($this->partner(), $request->user(), blueprint: $request->input('blueprint')),
            default => $this->blueprints->create($this->partner(), $request->user(), $data['key'], $data['name']),
        };

        return response()->json(['data' => $this->payload($draft), 'message' => __('studio.messages.created')], 201);
    }

    /** VB-4: a description becomes a draft (nothing is generated), with the AI's assumptions and questions. */
    public function draftWithAi(DraftBlueprintRequest $request, BlueprintDrafter $drafter): JsonResponse
    {
        $this->guard(houseOnly: true);
        $made = $drafter->draft($this->partner(), $request->user(), (string) $request->validated('description'));

        return response()->json([
            'data' => [...$this->payload($made['draft']), 'ai' => ['assumptions' => $made['assumptions'], 'questions' => $made['questions']]],
            'message' => __('studio.messages.ai_drafted'),
        ], 201);
    }

    public function show(string $blueprint): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $this->payload($this->draft($blueprint))]);
    }

    public function update(SaveBlueprintRequest $request, string $blueprint): JsonResponse
    {
        $this->guard();
        // The whole blueprint as sent (only its key and name are checked here; the Studio lists its problems).
        $draft = $this->blueprints->update($this->draft($blueprint), $request->input('blueprint'), (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->payload($draft), 'message' => __('studio.messages.saved')]);
    }

    public function destroy(EmptyRequest $request, string $blueprint): JsonResponse
    {
        $this->guard();
        $this->blueprints->delete($this->draft($blueprint), $request->user());

        return response()->json(['data' => null, 'message' => __('studio.messages.deleted')]);
    }

    /** Its problems, each with its place in the blueprint (for the editor). */
    public function check(EmptyRequest $request, string $blueprint): JsonResponse
    {
        $this->guard();
        $draft = $this->draft($blueprint);
        $problems = $this->workbench->problems($draft);

        return response()->json(['data' => ['ok' => $problems === [], 'mode' => $this->workbench->mode($draft), 'problems' => $problems]]);
    }

    /** The files code generation would write (nothing is written). */
    public function plan(string $blueprint): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => [...$this->workbench->plan($this->draft($blueprint)), 'can_generate' => $this->canGenerate()]]);
    }

    /** The modules it needs and that need it, with their events. */
    public function map(string $blueprint): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $this->workbench->map($this->draft($blueprint))]);
    }

    /** The blueprint as a JSON file (blueprint.json), to keep or to run make:erp-module on. */
    public function download(string $blueprint): Response
    {
        $this->guard();
        $draft = $this->draft($blueprint);
        $json = json_encode($draft->blueprint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$draft->key.'.blueprint.json"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * VB-6b: the chosen blueprints as one package file (.ospkg.json): its text
     * sent as made, so the page saves exactly the bytes that were hashed.
     */
    public function exportPackage(ExportPackageRequest $request, Packages $packages): JsonResponse
    {
        $this->guard();
        $made = $packages->export($this->partner(), $request->user(), $request->validated('ids'));

        return response()->json(['data' => ['filename' => $made['filename'], 'package' => $made['json']]]);
    }

    /** VB-6b: what importing a package would do; nothing is saved. */
    public function inspectPackage(InspectPackageRequest $request, Packages $packages): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $packages->inspect($this->partner(), (string) $request->validated('package'))]);
    }

    /** VB-6b: the chosen items of a package become drafts (all or none). */
    public function importPackage(ImportPackageRequest $request, Packages $packages): JsonResponse
    {
        $this->guard();
        $made = $packages->import($this->partner(), $request->user(), (string) $request->validated('package'), $request->validated('keys'));

        return response()->json([
            'data' => array_map(fn (StudioBlueprint $draft) => ['id' => $draft->id, 'key' => $draft->key, 'name' => $draft->name], $made),
            'message' => trans_choice('studio.messages.package_imported', count($made), ['count' => count($made)]),
        ], 201);
    }

    /** Makes the module's code on a developer machine (every file or none). */
    public function generate(EmptyRequest $request, string $blueprint): JsonResponse
    {
        $this->guard(houseOnly: true);
        $result = $this->workbench->generate($this->draft($blueprint), $request->user());

        return response()->json(['data' => $result, 'message' => __($result['mode'] === 'update' ? 'studio.messages.updated_code' : 'studio.messages.generated')]);
    }

    /**
     * The owners of the house partner, or of a partner whose agreement has
     * the Studio (VB-6c); some actions stay the house's own.
     */
    private function guard(bool $houseOnly = false): void
    {
        $partner = $this->partner();
        if (! StudioAccess::allowed($partner)) {
            throw StudioException::studioOff();
        }
        if ($houseOnly && ! $partner->is_house) {
            throw StudioException::notHouse();
        }
        $this->requireRole(PartnerUserRole::Owner);
    }

    private function canGenerate(): bool
    {
        return (bool) $this->partner()->is_house && Workbench::canGenerate();
    }

    private function draft(string $id): StudioBlueprint
    {
        return StudioBlueprint::query()->where('partner_id', $this->partner()->getKey())->whereKey($id)->first()
            ?? throw StudioException::notFound();
    }

    /** @return array<string, mixed> */
    private function payload(StudioBlueprint $draft): array
    {
        return [
            'id' => $draft->id,
            'key' => $draft->key,
            'name' => $draft->name,
            'blueprint' => $draft->blueprint,
            'version' => $draft->version,
            'mode' => $this->workbench->mode($draft),
            'summary' => $this->workbench->summary($draft),
            'generated_at' => $draft->generated_at?->toIso8601String(),
            'updated_at' => $draft->updated_at?->toIso8601String(),
        ];
    }
}
