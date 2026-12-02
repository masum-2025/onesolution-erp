<?php

namespace Modules\NoCode\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Modules\Generator\ModuleTextWriter;
use App\Platform\Modules\Generator\ModuleWriter;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Hrm\Directory\EmployeeDirectory;
use Modules\Hrm\Directory\EmployeeRecord;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Http\Requests\StepRequest;
use Modules\NoCode\Models\Record;
use Modules\NoCode\Runtime\Apps;
use Modules\NoCode\Runtime\Records;
use Modules\NoCode\Runtime\RecordValidator;
use Modules\NoCode\Runtime\Steps;
use Modules\NoCode\Runtime\Workspace;

/**
 * A no-code app's records (VB-5b), in the same shape a generated module's
 * API has, so the shared generated screens can show them: listed (search,
 * filters, pages) and read with "{app}.view", made, changed and removed
 * with "{app}.manage", at the unit in the address and the units below it.
 * The app must be installed and on for the unit's company.
 */
class RecordController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(private Apps $apps, private Records $records, private RecordValidator $validator, private Steps $steps) {}

    /** What the screens need once: the schema, who may write, the currency, link choices. */
    public function setup(string $organization, string $app): JsonResponse
    {
        $workspace = $this->open($organization, $app);
        Gate::authorize($workspace->permission('view'), $workspace->unit);
        $options = [];
        $employees = false;
        foreach ($workspace->definition->entities() as $entity) {
            foreach ($entity['fields'] as $field) {
                if ($field['type'] === 'belongs_to') {
                    $options[$field['entity']] ??= (object) $this->records->titles($workspace, $field['entity']);
                }
                $employees = $employees || $field['type'] === 'employee';
            }
        }

        return response()->json(['data' => [
            'schema' => (new ModuleWriter($workspace->definition))->screenSchema(),
            // VB-5c: the screens' texts (a generated module ships them as files), in both languages.
            'texts' => (object) array_map(fn (string $locale) => json_decode((new ModuleTextWriter($workspace->definition))->json($locale), true), ['en' => 'en', 'bn' => 'bn']),
            'app_version' => $workspace->install->app_version,
            // VB-6d: a promoted app is read-only here until its records move into the code module.
            'promoted' => $workspace->promoted,
            'can' => [
                'manage' => ! $workspace->promoted && Gate::allows($workspace->permission('manage'), $workspace->unit),
                'approve' => ! $workspace->promoted && $workspace->definition->needsApprove() && Gate::allows($workspace->permission('approve'), $workspace->unit),
            ],
            'currency' => $workspace->company->currency_code ?? null,
            'options' => (object) $options,
            'employees' => $employees && class_exists(EmployeeDirectory::class)
                ? (object) collect(app(EmployeeDirectory::class)->inUnits($workspace->company, $workspace->units, null, 2000))->mapWithKeys(fn (EmployeeRecord $employee) => [$employee->id => $employee->name])->all()
                : (object) [],
        ]]);
    }

    public function index(Request $request, string $organization, string $app, string $entity): JsonResponse
    {
        $workspace = $this->open($organization, $app, $entity);
        Gate::authorize($workspace->permission('view'), $workspace->unit);
        $rules = ['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']];
        foreach ($workspace->entity['filters'] as $name) {
            $field = $workspace->fields()[$name];
            $rules[$name] = match ($field['type']) {
                'enum' => ['nullable', 'in:'.implode(',', array_keys($field['options']))],
                'boolean' => ['nullable', 'boolean'],
                default => ['nullable', 'string', 'size:26'],
            };
        }
        if (($workflow = $workspace->entity['blocks']['workflow']) !== null) {
            $rules['status'] = ['nullable', 'in:'.implode(',', array_keys($workflow['states']))];
        }
        $page = $this->records->search($workspace, $request->validate($rules))->paginate(PerPage::from($request, 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (Record $record) => $this->present($workspace, $record))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(string $organization, string $app, string $entity, string $record): JsonResponse
    {
        $workspace = $this->open($organization, $app, $entity);
        Gate::authorize($workspace->permission('view'), $workspace->unit);

        return response()->json(['data' => $this->present($workspace, $this->records->find($workspace, $record))]);
    }

    public function store(Request $request, string $organization, string $app, string $entity): JsonResponse
    {
        $workspace = $this->open($organization, $app, $entity);
        Gate::authorize($workspace->permission('manage'), $workspace->unit);
        $workspace->assertWritable();
        $record = $this->records->save($workspace, null, $this->validator->validate($workspace, $request, true), $request->user());

        return response()->json(['data' => $this->present($workspace, $record)], $record->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, string $organization, string $app, string $entity, string $record): JsonResponse
    {
        $workspace = $this->open($organization, $app, $entity);
        $found = $this->records->find($workspace, $record);
        Gate::authorize($workspace->permission('manage'), $workspace->unit);
        $workspace->assertWritable();
        $saved = $this->records->save($workspace, $found, $this->validator->validate($workspace, $request, false), $request->user());

        return response()->json(['data' => $this->present($workspace, $saved)]);
    }

    public function destroy(Request $request, string $organization, string $app, string $entity, string $record): Response
    {
        $workspace = $this->open($organization, $app, $entity);
        $found = $this->records->find($workspace, $record);
        Gate::authorize($workspace->permission('manage'), $workspace->unit);
        $workspace->assertWritable();
        $version = (int) $request->validate(['base_version' => ['required', 'integer', 'min:1']])['base_version'];
        $this->records->delete($workspace, $found, $version, $request->user());

        return response()->noContent();
    }

    /** VB-5b-2: one workflow step, with the step's permission ("{app}.manage" or "{app}.approve") at the unit and the record's version. */
    public function act(StepRequest $request, string $organization, string $app, string $entity, string $record, string $step): JsonResponse
    {
        $workspace = $this->open($organization, $app, $entity);
        $rule = $this->steps->step($workspace, $step) ?? throw NoCodeException::unknownStep();
        $found = $this->records->find($workspace, $record);
        Gate::authorize($workspace->permission($rule['permission']), $workspace->unit);
        $workspace->assertWritable();
        $data = $request->validated();
        $moved = $this->steps->move($workspace, $found, $step, (int) $data['base_version'], $request->user(), $data['note'] ?? null);

        return response()->json(['data' => $this->present($workspace, $moved)]);
    }

    /** VB-5b-2: the approval decisions on a record (who, when, what, the note), read with "{app}.view". */
    public function decisions(string $organization, string $app, string $entity, string $record): JsonResponse
    {
        $workspace = $this->open($organization, $app, $entity);
        Gate::authorize($workspace->permission('view'), $workspace->unit);

        return response()->json(['data' => $this->steps->decisions($workspace, $this->records->find($workspace, $record))]);
    }

    private function open(string $organization, string $app, ?string $entity = null): Workspace
    {
        return $this->apps->open($this->findVisible($organization), $app, $entity);
    }

    /** @return array<string, mixed> A record as the screens read it: its fields by column, number, status, version. */
    private function present(Workspace $workspace, Record $record): array
    {
        $fields = [];
        foreach ($workspace->fields() as $field) {
            $value = $record->data[$field['column']] ?? null;
            $fields[$field['column']] = $field['type'] === 'translatable' && $value !== null ? (object) $value : $value;
        }

        return [
            'id' => $record->getKey(),
            'unit_id' => $record->unit_id,
            ...$fields,
            'number' => $record->number,
            'status' => $record->status,
            'submitted_by' => $record->submitted_by,
            'journal_id' => $record->journal_id,
            'reversal_journal_id' => $record->reversal_journal_id,
            'title' => $record->title,
            'currency' => $record->currency,
            'app_version' => $record->app_version,
            'version' => $record->version,
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }
}
