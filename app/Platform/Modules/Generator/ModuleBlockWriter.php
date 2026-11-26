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
}
