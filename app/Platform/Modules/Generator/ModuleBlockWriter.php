<?php

namespace App\Platform\Modules\Generator;

/**
 * The files of a generated module's blocks (Blueprint v2, VB-0) that stand
 * on their own: the numbering sequence and its service, and papers on
 * records (model, service, request, controller, signed download route).
 * The blocks' parts inside the entity files are written by ModuleWriter.
 */
final class ModuleBlockWriter
{
    private string $key;

    private string $studly;

    private string $slug;

    public function __construct(private ModuleDefinition $definition)
    {
        $this->key = $definition->key();
        $this->studly = $definition->studly();
        $this->slug = $definition->slug();
    }

    public function sequenceModel(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** The next number per numbered entity (kind) and year (made by make:erp-module). */
#[Fillable(['organization_id', 'kind', 'year', 'next'])]
class Sequence extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public \$timestamps = false;

    protected \$table = '{$this->key}_sequences';

    protected function casts(): array
    {
        return ['year' => 'integer', 'next' => 'integer'];
    }
}

PHP;
    }

    public function numbers(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\\{$this->studly}\\Models\\Sequence;

/**
 * Record numbers: the prefix rule of the entity at the unit
 * ({$this->key}.ENTITY_number_prefix), the year and a running count per year
 * ("SR-2026-00001"). Taken inside the caller's transaction with the row
 * locked, so a number is never given twice.
 */
class Numbers
{
    public function __construct(private {$this->studly}Store \$store) {}

    public function next(Organization \$company, Organization \$unit, string \$kind): string
    {
        \$year = (int) now()->format('Y');
        \$sequence = \$this->store->query(Sequence::class, \$company)->where('kind', \$kind)->where('year', \$year)->lockForUpdate()->first();
        if (\$sequence === null) {
            \$sequence = new Sequence;
            \$sequence->fill(['organization_id' => \$company->getKey(), 'kind' => \$kind, 'year' => \$year, 'next' => 1]);
        }
        \$number = \$sequence->next;
        \$sequence->next = \$number + 1;
        \$sequence->save();

        return sprintf('%s-%d-%05d', (string) \$this->store->rule("{\$kind}_number_prefix", \$unit), \$year, \$number);
    }
}

PHP;
    }

    public function fileModel(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A paper on a record of the module, kept on the private disk (made by make:erp-module). */
#[Fillable(['organization_id', 'entity', 'record_id', 'title', 'file_path', 'mime', 'size_bytes', 'uploaded_by'])]
class AttachedFile extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    protected \$table = '{$this->key}_attached_files';

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}

PHP;
    }

    public function files(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\\{$this->studly}\\Exceptions\\{$this->studly}Exception;
use Modules\\{$this->studly}\\Models\\AttachedFile;

/**
 * Papers on records: kept on the private disk, never in public; opened
 * only through a link signed for a few minutes, and every opening is in
 * the audit log. Checked by name and by content (PDF or image; never SVG
 * or HTML), against the size rule {$this->key}.file_max_kb at the record's
 * unit, and against the most a record may hold.
 */
class AttachedFiles
{
    public const TYPES = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
    ];

    public const LINK_MINUTES = 5;

    public function __construct(private {$this->studly}Store \$store, private AuditLogger \$audit) {}

    /** @return Collection<int, AttachedFile> */
    public function of(Organization \$company, string \$entity, string \$recordId): Collection
    {
        return \$this->store->query(AttachedFile::class, \$company)->where('entity', \$entity)->where('record_id', \$recordId)->orderBy('created_at')->orderBy('id')->get();
    }

    public function find(Organization \$company, string \$entity, string \$recordId, string \$id): AttachedFile
    {
        return \$this->store->query(AttachedFile::class, \$company)->where('entity', \$entity)->where('record_id', \$recordId)->whereKey(\$id)->first()
            ?? throw {$this->studly}Exception::notFound('file');
    }

    public function add(Organization \$company, string \$entity, Model \$record, UploadedFile \$file, ?string \$title, int \$maxFiles, User \$actor): AttachedFile
    {
        \$type = \$this->check(\$this->store->unit(\$record->unit_id), \$file);
        if (\$this->of(\$company, \$entity, \$record->getKey())->count() >= \$maxFiles) {
            throw ValidationException::withMessages(['file' => __('{$this->key}::messages.validation.too_many_files', ['max' => \$maxFiles])]);
        }
        \$path = \$file->storeAs("{$this->slug}/{\$company->getKey()}/{\$entity}/{\$record->getKey()}", Str::ulid().'.'.\$type, 'local');
        \$title = trim((string) \$title) ?: pathinfo(\$file->getClientOriginalName(), PATHINFO_FILENAME);
        \$saved = new AttachedFile;
        \$saved->fill([
            'organization_id' => \$company->getKey(), 'entity' => \$entity, 'record_id' => \$record->getKey(),
            'title' => mb_substr(\$title, 0, 150) ?: \$type, 'file_path' => \$path, 'mime' => (string) \$file->getMimeType(),
            'size_bytes' => (int) \$file->getSize(), 'uploaded_by' => \$actor->getKey(),
        ])->save();
        \$this->audit->record('{$this->key}.file_added', \$saved, new: ['entity' => \$entity, 'record_id' => \$record->getKey(), 'title' => \$saved->title],
            actor: \$actor, organizationId: \$company->getKey());

        return \$saved;
    }

    public function remove(Organization \$company, AttachedFile \$file, User \$actor): void
    {
        Storage::disk('local')->delete(\$file->file_path);
        \$file->delete();
        \$this->audit->record('{$this->key}.file_removed', \$file, old: ['entity' => \$file->entity, 'record_id' => \$file->record_id, 'title' => \$file->title],
            actor: \$actor, organizationId: \$company->getKey());
    }

    /** Every paper of a record that is being removed. */
    public function removeAll(Organization \$company, string \$entity, string \$recordId): void
    {
        foreach (\$this->of(\$company, \$entity, \$recordId) as \$file) {
            Storage::disk('local')->delete(\$file->file_path);
            \$file->delete();
        }
    }

    /** A link that opens the file for a few minutes (the module's routes/web.php). */
    public function link(AttachedFile \$file): string
    {
        return URL::temporarySignedRoute('{$this->key}.files.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => \$file->organization_id, 'file' => \$file->getKey(),
        ], absolute: false);
    }

    public function recordDownload(AttachedFile \$file, ?User \$actor): void
    {
        \$this->audit->record('{$this->key}.file_opened', \$file, new: ['entity' => \$file->entity, 'record_id' => \$file->record_id], actor: \$actor, organizationId: \$file->organization_id);
    }

    /** @return array<string, mixed> */
    public static function present(AttachedFile \$file): array
    {
        return [
            'id' => \$file->getKey(), 'title' => \$file->title, 'mime' => \$file->mime, 'size_bytes' => \$file->size_bytes,
            'created_at' => \$file->created_at?->toIso8601String(),
        ];
    }

    private function check(Organization \$unit, UploadedFile \$file): string
    {
        \$maxKb = (int) \$this->store->rule('file_max_kb', \$unit);
        \$type = mb_strtolower(\$file->getClientOriginalExtension());
        \$type = \$type === 'jpeg' ? 'jpg' : \$type;
        if (! isset(self::TYPES[\$type]) || ! in_array(\$file->getMimeType(), self::TYPES[\$type], true)) {
            throw ValidationException::withMessages(['file' => __('{$this->key}::messages.validation.file_type', ['types' => strtoupper(implode(', ', array_keys(self::TYPES)))])]);
        }
        if (\$file->getSize() > \$maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('{$this->key}::messages.validation.file_size', ['max' => \$maxKb])]);
        }

        return \$type;
    }
}

PHP;
    }

    public function fileRequest(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A paper added to a record: the file (its type and size are checked by AttachedFiles) and an optional title. */
class AttachedFileRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
            'title' => ['nullable', 'string', 'max:150'],
        ];
    }
}

PHP;
    }

    public function fileController(): string
    {
        $entries = [];
        $uses = [];
        foreach ($this->definition->entities() as $entity) {
            if ($entity['blocks']['attachments'] === null) {
                continue;
            }
            $uses[] = "use Modules\\{$this->studly}\\Models\\{$entity['class']};";
            $locked = $entity['blocks']['workflow'] !== null && $entity['blocks']['workflow']['locked'] !== [];
            if ($locked) {
                $uses[] = "use Modules\\{$this->studly}\\Services\\{$entity['plural_class']};";
            }
            $lockedText = $locked ? "{$entity['plural_class']}::LOCKED" : '[]';
            $entries[] = "'{$entity['name']}' => ['model' => {$entity['class']}::class, 'max_files' => {$entity['blocks']['attachments']['max_files']}, 'locked' => {$lockedText}]";
        }
        sort($uses);
        $useText = implode("\n", array_unique($uses));
        $entriesText = implode(",\n        ", $entries);

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\\{$this->studly}\\Exceptions\\{$this->studly}Exception;
use Modules\\{$this->studly}\\Http\\Controllers\\Concerns\\Finds{$this->studly};
use Modules\\{$this->studly}\\Http\\Requests\\AttachedFileRequest;
use Modules\\{$this->studly}\\Models\\AttachedFile;
{$useText}
use Modules\\{$this->studly}\\Services\\AttachedFiles;
use Modules\\{$this->studly}\\Services\\{$this->studly}Store;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Papers on records of the unit and the units below it: listed and opened
 * (a short-lived signed link) with {$this->key}.view; added and removed with
 * {$this->key}.manage, never while the record's status locks it.
 */
class FileController extends Controller
{
    use Finds{$this->studly};

    /** The entities that hold papers: their model, how many a record may hold, the states that lock them. */
    private const ENTITIES = [
        {$entriesText},
    ];

    public function __construct(private {$this->studly}Store \$store, private AttachedFiles \$files) {}

    public function index(string \$organization, string \$record, string \$entity): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->record(\$unit, \$company, \$entity, \$record);
        Gate::authorize('{$this->key}.view', \$unit);

        return response()->json(['data' => \$this->files->of(\$company, \$entity, \$found->getKey())->map(fn (AttachedFile \$file) => AttachedFiles::present(\$file))->values()]);
    }

    public function link(string \$organization, string \$record, string \$file, string \$entity): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->record(\$unit, \$company, \$entity, \$record);
        Gate::authorize('{$this->key}.view', \$unit);

        return response()->json(['data' => [
            'url' => \$this->files->link(\$this->files->find(\$company, \$entity, \$found->getKey(), \$file)), 'expires_in_minutes' => AttachedFiles::LINK_MINUTES,
        ]]);
    }

    public function store(AttachedFileRequest \$request, string \$organization, string \$record, string \$entity): JsonResponse
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->record(\$unit, \$company, \$entity, \$record);
        Gate::authorize('{$this->key}.manage', \$unit);
        \$this->refuseLocked(\$entity, \$found);
        \$saved = \$this->files->add(\$company, \$entity, \$found, \$request->file('file'), \$request->validated('title'), self::ENTITIES[\$entity]['max_files'], \$request->user());

        return response()->json(['data' => AttachedFiles::present(\$saved)], 201);
    }

    public function destroy(Request \$request, string \$organization, string \$record, string \$file, string \$entity): Response
    {
        [\$unit, \$company] = \$this->workplace(\$organization);
        \$found = \$this->record(\$unit, \$company, \$entity, \$record);
        Gate::authorize('{$this->key}.manage', \$unit);
        \$this->refuseLocked(\$entity, \$found);
        \$this->files->remove(\$company, \$this->files->find(\$company, \$entity, \$found->getKey(), \$file), \$request->user());

        return response()->noContent();
    }

    /** Only through a short-lived signed link from link(). */
    public function download(Request \$request, string \$organization, string \$file): StreamedResponse
    {
        \$found = AttachedFile::inTenantOf(\$organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', \$organization)->whereKey(\$file)->first();
        abort_if(\$found === null || ! Storage::disk('local')->exists(\$found->file_path), 404);
        \$this->files->recordDownload(\$found, \$request->user());
        // A safe file name (titles may hold any script or quote).
        \$name = (Str::slug(\$found->title) ?: 'file').'.'.pathinfo(\$found->file_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download(\$found->file_path, \$name, [
            'Content-Type' => \$found->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function record(\$unit, \$company, string \$entity, string \$id): Model
    {
        abort_unless(isset(self::ENTITIES[\$entity]), 404);

        return \$this->store->query(self::ENTITIES[\$entity]['model'], \$company)->whereKey(\$id)->whereIn('unit_id', \$this->store->subtreeIds(\$unit))->first()
            ?? throw {$this->studly}Exception::notFound(\$entity);
    }

    private function refuseLocked(string \$entity, Model \$record): void
    {
        if (in_array(\$record->getAttribute('status'), self::ENTITIES[\$entity]['locked'], true)) {
            throw {$this->studly}Exception::locked((string) \$record->getAttribute('status'));
        }
    }
}

PHP;
    }

    public function webRoutes(): string
    {
        return <<<PHP
<?php

use Illuminate\Support\Facades\Route;
use Modules\\{$this->studly}\\Http\\Controllers\\FileController;

// A paper on a record: only through a short-lived signed link (FileController::link).
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/{$this->slug}/{organization}/{file}', [FileController::class, 'download'])
    ->middleware('signed:relative')
    ->name('{$this->key}.files.download');

PHP;
    }

    /** A workflow step: the record's version and, for approval, an optional note (turning down needs one: the service checks). */
    public function stepRequest(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** One workflow step on a record: its version (a stale screen is refused) and a note for the decision. */
class StepRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}

PHP;
    }

    public function decisionModel(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Models;

use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An approval decision on a record (approved, turned down, or approved on sending within the limit); never changed. */
#[Fillable(['organization_id', 'entity', 'record_id', 'step', 'outcome', 'from_status', 'to_status', 'note', 'decided_by'])]
class Decision extends Model
{
    use BelongsToOrganization, HasUlids, UsesTenantDatabase;

    public const UPDATED_AT = null;

    protected \$table = '{$this->key}_decisions';
}

PHP;
    }

    public function decisions(): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Modules\\{$this->studly}\\Models\\Decision;

/**
 * Approval decisions (maker-checker): one row per decision, written in the
 * step's transaction and never changed or removed, so the record's history
 * stays as it happened (who, when, from and to which status, the note).
 */
class Decisions
{
    public function __construct(private {$this->studly}Store \$store) {}

    public function record(Organization \$company, string \$entity, Model \$record, string \$step, string \$from, string \$outcome, ?string \$note, User \$actor): Decision
    {
        \$decision = new Decision;
        \$decision->fill([
            'organization_id' => \$company->getKey(), 'entity' => \$entity, 'record_id' => \$record->getKey(), 'step' => \$step,
            'outcome' => \$outcome, 'from_status' => \$from, 'to_status' => (string) \$record->getAttribute('status'),
            'note' => \$note === null ? null : mb_substr(\$note, 0, 500), 'decided_by' => \$actor->getKey(),
        ])->save();

        return \$decision;
    }

    /**
     * A record's decisions, oldest first, with the names of who took them.
     *
     * @return list<array<string, mixed>>
     */
    public function of(Organization \$company, string \$entity, string \$recordId): array
    {
        \$decisions = \$this->store->query(Decision::class, \$company)->where('entity', \$entity)->where('record_id', \$recordId)
            ->orderBy('created_at')->orderBy('id')->get();
        \$names = User::query()->whereKey(\$decisions->pluck('decided_by')->unique()->values()->all())->pluck('name', 'id')->all();

        return \$decisions->map(fn (Decision \$decision) => [
            'id' => \$decision->getKey(), 'step' => \$decision->step, 'outcome' => \$decision->outcome,
            'from_status' => \$decision->from_status, 'to_status' => \$decision->to_status, 'note' => \$decision->note,
            'decided_by' => \$decision->decided_by, 'decided_by_name' => \$names[\$decision->decided_by] ?? null,
            'created_at' => \$decision->created_at?->toIso8601String(),
        ])->values()->all();
    }
}

PHP;
    }

    /**
     * The portal block: the entity as a portal record kind (App\Platform\Portal), so a client can link a
     * person (a member, a customer) to their own record. Lookups name the company (no tenant context while
     * joining), stay in the unit and the units below it, and show only the blueprint's details.
     *
     * @param  array<string, mixed>  $entity
     */
    public function portalSubjects(array $entity): string
    {
        $portal = $entity['blocks']['portal'];
        $class = $entity['class'];
        $fields = $entity['fields'];
        $relations = '['.implode(', ', array_map(fn ($relation) => "'{$relation}'", $portal['relations'])).']';
        $states = $portal['states'] === null ? '' : "\n            ->whereIn('status', self::STATES)";
        $statesConst = $portal['states'] === null ? '' : "\n\n    /** Only records in these states are shown or linked. */\n    public const STATES = ['".implode("', '", $portal['states'])."'];";
        $search = array_map(fn ($name) => $fields[$name]['column'], array_values(array_filter($entity['search'], fn ($name) => in_array($fields[$name]['type'], ['text', 'long_text'], true))));
        if ($search === [] && $fields[$entity['title']]['type'] === 'text') {
            $search[] = $fields[$entity['title']]['column'];
        }
        if ($entity['blocks']['numbering'] !== null) {
            $search[] = 'number';
        }
        $ors = implode('', array_map(fn ($index, $column) => ($index === 0 ? '$match->whereLike' : '->orWhereLike')."('{$column}', \$like)", array_keys($search), $search));
        $searchText = $search === [] ? "\$term !== '' ? null : \$query" : "\$query->when(\$term !== '', fn (\$inner) => \$inner->where(fn (\$match) => {$ors}))";
        $text = "{$this->key}::portal.{$entity['name']}";
        $details = [];
        if ($entity['blocks']['numbering'] !== null) {
            $details[] = "'number' => ['label' => \$label('number'), 'value' => \$record->number]";
        }
        $money = false;
        foreach ($portal['details'] as $name) {
            $field = $fields[$name];
            $column = $field['column'];
            $value = match ($field['type']) {
                'translatable' => "\$record->textIn('{$column}', \$locale)",
                'date' => "\$record->{$column}?->toDateString()",
                'boolean' => "\$record->{$column} === null ? null : __('{$this->key}::portal.'.(\$record->{$column} ? 'yes' : 'no'), [], \$locale)",
                'enum' => "\$record->{$column} === null ? null : __(\"{$text}.options.{$name}.{\$record->{$column}}\", [], \$locale)",
                'money' => "\$record->{$column} === null ? null : MoneyText::shown((int) \$record->{$column}, (string) \$record->currency, \$locale ?? app()->getLocale())",
                'quantity' => "\$record->{$column} === null ? null : self::quantity((int) \$record->{$column})",
                default => "\$record->{$column}",
            };
            $money = $money || $field['type'] === 'money';
            $details[] = "'{$name}' => ['label' => \$label('{$name}'), 'value' => {$value}]";
        }
        if ($entity['blocks']['workflow'] !== null) {
            $details[] = "'status' => ['label' => \$label('status'), 'value' => __(\"{$text}.states.{\$record->status}\", [], \$locale)]";
        }
        $detailsText = implode(",\n            ", $details);
        $moneyUse = $money ? "use App\\Platform\\Support\\MoneyText;\n" : '';
        // With child records shown (VB-2b), the portal home opens the module's own portal page.
        $hasPage = $portal['children'] !== [];
        $pageUse = $hasPage ? "use App\\Platform\\Portal\\Contracts\\PortalSubjectPage;\n" : '';
        $implements = $hasPage ? 'PortalSubjectPage, PortalSubjectProvider' : 'PortalSubjectProvider';
        $pagePath = ! $hasPage ? '' : "\n\n    /** The module's portal page: the record's own child records. */\n    public function portalPath(PortalSubject \$subject): ?string\n    {\n        return \"/portal/{$this->slug}/".str_replace('_', '-', $entity['plural_name'])."/{\$subject->id}\";\n    }";
        $quantity = ! in_array('quantity', array_map(fn ($name) => $fields[$name]['type'], $portal['details']), true) ? '' : <<<'PHP'


    /** Thousandths as people write them: 2500 -> "2.5". */
    private static function quantity(int $milli): string
    {
        $fraction = rtrim(str_pad((string) (abs($milli) % 1000), 3, '0', STR_PAD_LEFT), '0');

        return ($milli < 0 ? '-' : '').intdiv(abs($milli), 1000).($fraction === '' ? '' : '.'.$fraction);
    }
PHP;

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Portal;

{$pageUse}use App\Platform\Portal\Contracts\PortalSubjectProvider;
use App\Platform\Portal\PortalSubject;
{$moneyUse}use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Modules\\{$this->studly}\\Models\\{$class};
use Modules\\{$this->studly}\\Services\\{$entity['plural_class']};
use Modules\\{$this->studly}\\Services\\{$this->studly}Store;

/**
 * {$entity['label']['en']} as a portal record kind ({$portal['key']}): a client links a person to their own
 * record, and the person sees that record only, with only the fields listed here; never other records.
 * Lookups name the company (no tenant context while joining) and stay inside the given unit and the
 * units below it; a group has none of its own.
 */
class {$class}Subjects implements {$implements}
{
    public const KEY = '{$portal['key']}';

    /** How a person can relate to such a record. */
    public const RELATIONS = {$relations};{$statesConst}

    public function __construct(private {$this->studly}Store \$store) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(?string \$locale = null): string
    {
        return __('{$text}.label', [], \$locale);
    }

    public function relations(): array
    {
        return self::RELATIONS;
    }

    public function find(Organization \$organization, string \$id): ?PortalSubject
    {
        \$record = \$this->records(\$organization)?->whereKey(\$id)->first();

        return \$record === null ? null : \$this->subject(\$record);
    }

    public function search(Organization \$organization, string \$term, int \$limit = 20): array
    {
        \$query = \$this->records(\$organization);
        if (\$query === null) {
            return [];
        }
        \$like = '%'.addcslashes(\$term, '%_\\\\').'%';
        \$query = {$searchText};

        return \$query === null ? [] : \$query->orderByDesc('created_at')->limit(\$limit)->get()->map(fn ({$class} \$record) => \$this->subject(\$record))->all();
    }

    public function details(PortalSubject \$subject, ?string \$locale = null): array
    {
        \$record = \$this->records(Organization::query()->findOrFail(\$subject->organizationId))?->whereKey(\$subject->id)->firstOrFail();
        \$label = fn (string \$field) => __("{$text}.fields.{\$field}", [], \$locale);

        return [
            {$detailsText},
        ];
    }

    /**
     * The records of the unit and the units below it (in the shown states); none for a group.
     *
     * @return Builder<{$class}>|null
     */
    private function records(Organization \$organization): ?Builder
    {
        if (\$organization->type === OrganizationType::Group) {
            return null;
        }
        \$company = rescue(fn () => \$this->store->companyOf(\$organization), null, false);

        return \$company === null ? null : \$this->store->query({$class}::class, \$company)
            ->whereIn('unit_id', \$this->store->subtreeIds(\$organization)){$states};
    }

    private function subject({$class} \$record): PortalSubject
    {
        return new PortalSubject(self::KEY, (string) \$record->getKey(), (string) \$record->unit_id, {$entity['plural_class']}::title(\$record));
    }{$pagePath}{$quantity}
}

PHP;
    }

    /**
     * The portal page of a record kind with child records (VB-2b): read only, for portal
     * members linked to the record; the record's details and, per child kind, its records
     * in the listed states with only the listed fields, in pages. Anything else is the same 404.
     *
     * @param  array<string, mixed>  $entity
     */
    public function portalController(array $entity): string
    {
        $class = $entity['class'];
        $entities = $this->definition->entities();
        $uses = [];
        $methods = '';
        $rows = '';
        foreach ($entity['blocks']['portal']['children'] as $child) {
            $kind = $entities[$child['entity']];
            $uses[] = "use Modules\\{$this->studly}\\Models\\{$kind['class']};";
            $method = lcfirst($kind['plural_class']);
            $row = lcfirst($kind['class']).'Row';
            $via = $kind['fields'][$child['via']]['column'];
            $states = $child['states'] === null ? '' : "\n            ->whereIn('status', ['".implode("', '", $child['states'])."'])";
            $parts = ["'id' => \$record->getKey()"];
            if ($kind['blocks']['numbering'] !== null) {
                $parts[] = "'number' => \$record->number";
            }
            if ($kind['blocks']['workflow'] !== null) {
                $parts[] = "'status' => \$record->status";
            }
            $money = false;
            foreach ($child['details'] as $name) {
                $field = $kind['fields'][$name];
                $column = $field['column'];
                $money = $money || $field['type'] === 'money';
                $parts[] = match ($field['type']) {
                    'translatable' => "'{$column}' => (object) \$record->texts('{$column}')",
                    'date' => "'{$column}' => \$record->{$column}?->toDateString()",
                    default => "'{$column}' => \$record->{$column}",
                };
            }
            if ($money) {
                $parts[] = "'currency' => \$record->currency";
            }
            $body = implode(",\n            ", $parts);
            $methods .= <<<PHP


    /** {$kind['plural']['en']} of the record, newest first, in pages. */
    public function {$method}(Request \$request, string \$subject): JsonResponse
    {
        \$request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        [\$found, \$organization, \$company] = \$this->subject(\$subject);
        \$page = \$this->store->query({$kind['class']}::class, \$company)->whereIn('unit_id', \$this->store->subtreeIds(\$organization))
            ->where('{$via}', \$found->id){$states}
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(PerPage::from(\$request, 25));

        return response()->json([
            'data' => collect(\$page->items())->map(fn ({$kind['class']} \$record) => \$this->{$row}(\$record))->values(),
            'meta' => ['total' => \$page->total(), 'page' => \$page->currentPage(), 'last_page' => \$page->lastPage()],
        ]);
    }
PHP;
            $rows .= <<<PHP


    /** @return array<string, mixed> Only the fields the blueprint shows in the portal. */
    private function {$row}({$kind['class']} \$record): array
    {
        return [
            {$body},
        ];
    }
PHP;
        }
        sort($uses);
        $useText = implode("\n", array_unique($uses));
        $names = "['".implode("', '", array_map(fn ($child) => $child['entity'], $entity['blocks']['portal']['children']))."']";

        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Http\\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Portal\PortalAccess;
use App\Platform\Portal\PortalSubject;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\\{$this->studly}\\Exceptions\\{$this->studly}Exception;
{$useText}
use Modules\\{$this->studly}\\Portal\\{$class}Subjects;
use Modules\\{$this->studly}\\Services\\{$this->studly}Store;

/**
 * A person's own {$entity['label']['en']} in the company's portal (B2B2C, made by make:erp-module): portal
 * members only, and only the records the company linked to them (still shown in the portal). Read only;
 * only the fields the blueprint lists. Another record, a staff member or a record no longer shown: the same 404.
 */
class Portal{$class}Controller extends Controller
{
    public function __construct(
        private {$this->studly}Store \$store,
        private {$class}Subjects \$subjects,
        private PortalAccess \$portal,
        private CurrentContext \$context,
    ) {}

    public function show(string \$subject): JsonResponse
    {
        [\$found, \$organization] = \$this->subject(\$subject);

        return response()->json(['data' => [
            'organization' => \$organization->displayName(),
            'subject' => ['id' => \$found->id, 'name' => \$found->name, 'details' => array_values(\$this->subjects->details(\$found))],
            'children' => {$names},
        ]]);
    }{$methods}

    /**
     * The linked record, found again in the portal's unit and below (and in a shown state).
     *
     * @return array{0: PortalSubject, 1: Organization, 2: Organization}
     */
    private function subject(string \$id): array
    {
        \$organization = \$this->context->organization();
        if (! \$this->portal->isPortal() || ! in_array(\$id, \$this->portal->subjectIds({$class}Subjects::KEY), true)) {
            throw {$this->studly}Exception::notFound('{$entity['name']}');
        }
        \$found = \$this->subjects->find(\$organization, \$id) ?? throw {$this->studly}Exception::notFound('{$entity['name']}');

        return [\$found, \$organization, \$this->store->companyOf(\$organization)];
    }{$rows}
}

PHP;
    }

    /** The event a posted record sends (manifest "KEY.ENTITY.posted"), after the step's transaction; ids only. */
    public function postedEvent(array $entity): string
    {
        return <<<PHP
<?php

namespace Modules\\{$this->studly}\\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A {$entity['label']['en']} was posted to the company's books (or posted back: reversed).
 * Manifest event "{$this->key}.{$entity['name']}.posted". Ids only; sent once the step is saved.
 */
class {$entity['class']}Posted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string \$companyId,
        public string \$recordId,
        public string \$journalId,
        public bool \$reversed,
    ) {}

    public function name(): string
    {
        return '{$this->key}.{$entity['name']}.posted';
    }
}

PHP;
    }
}
