<?php

namespace Modules\Projects\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\ProjectFile;
use Modules\Projects\Models\Task;
use Throwable;
use ZipArchive;

/**
 * Files on a project and its tasks (PJ-5), the same way as the other
 * modules' papers: kept on the private disk, never in public; opened only
 * through a link signed for a few minutes, every opening audited. A file is
 * recognised by its content (never its name or what the browser said):
 * PDF, pictures, Word, Excel and PowerPoint; never SVG, HTML or archives.
 * The size and the count come from rules. Who runs the project's tasks
 * adds, renames, shares with the client and removes files; a task's own
 * people add files to that task, and rename or remove their own. Files
 * change only while the project is open; a closed project keeps them.
 */
class ProjectFiles
{
    /** Content types a file may have, by what the file is. */
    public const MIME_TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    /** Office files are zip archives, recognised by the part inside them. */
    private const OFFICE_PARTS = [
        'word/document.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xl/workbook.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt/presentation.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    public const LINK_MINUTES = 5;

    public function __construct(
        private Workplace $place,
        private Teams $teams,
        private Tasks $tasks,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /**
     * The project's files, newest first; only one task's when it is named.
     *
     * @return Collection<int, ProjectFile>
     */
    public function of(Project $project, ?string $taskId = null): Collection
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())
            ->when($taskId !== null, fn (Builder $query) => $query->where('task_id', $taskId))
            ->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /**
     * The files shared with the client, per project (for the portal).
     *
     * @param  list<string>  $projectIds
     * @return Collection<string, Collection<int, ProjectFile>>
     */
    public function sharedOf(string $organizationId, array $projectIds): Collection
    {
        if ($projectIds === []) {
            return collect();
        }

        return ProjectFile::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('project_id', $projectIds)->where('shared_with_client', true)
            ->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('project_id');
    }

    public function find(Project $project, string $id): ProjectFile
    {
        return $this->query($project->organization_id)->where('project_id', $project->getKey())->whereKey($id)->first()
            ?? throw ProjectsException::fileNotFound();
    }

    /** Whether the person may add files here: who runs the tasks, or one of the task's people for that task. */
    public function canAdd(Project $project, ?Task $task, User $user): bool
    {
        return $project->isOpen() && ($this->teams->canManage($project, $user) || ($task !== null && $this->tasks->isOn($task, $user)));
    }

    /** Rename or remove: who runs the tasks, or who added it. */
    public function canChange(Project $project, ProjectFile $file, User $user): bool
    {
        return $project->isOpen() && ($file->uploaded_by === $user->getKey() || $this->teams->canManage($project, $user));
    }

    /** Share with the client or stop sharing: who runs the tasks. */
    public function canShare(Project $project, User $user): bool
    {
        return $project->isOpen() && $this->teams->canManage($project, $user);
    }

    /**
     * @param  array{title?: ?string, shared_with_client?: bool, op_id?: ?string}  $data
     */
    public function add(Project $project, ?Task $task, UploadedFile $upload, array $data, User $actor): ProjectFile
    {
        $unit = Organization::query()->findOrFail($project->organization_id);
        $opId = $data['op_id'] ?? null;
        if ($opId !== null && ($done = $this->query($project->organization_id)->where('project_id', $project->getKey())->where('op_id', $opId)->first()) !== null) {
            return $done;
        }
        $mime = $this->checked($unit, $upload);
        $path = $upload->storeAs("projects/{$project->organization_id}/{$project->getKey()}", Str::ulid().'.'.self::MIME_TYPES[$mime], 'local');
        if ($path === false) {
            throw ValidationException::withMessages(['file' => __('projects::projects.validation.file_not_saved')]);
        }

        try {
            return $this->place->transaction($unit, function () use ($unit, $project, $task, $upload, $data, $opId, $mime, $path, $actor) {
                $this->lockedProject($project);
                $max = (int) $this->rules->get('projects.max_files', $this->contexts->forOrganization($unit));
                if ($this->query($project->organization_id)->where('project_id', $project->getKey())->count() >= $max) {
                    throw ProjectsException::tooManyFiles($max);
                }
                $title = trim((string) ($data['title'] ?? '')) ?: $this->safeName(pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME));
                $file = new ProjectFile;
                $file->fill([
                    'organization_id' => $project->organization_id, 'project_id' => $project->getKey(), 'task_id' => $task?->getKey(),
                    'title' => mb_substr($title, 0, 150) ?: self::MIME_TYPES[$mime], 'file_path' => $path, 'mime' => $mime,
                    'size_bytes' => (int) $upload->getSize(),
                    // Only who runs the tasks decides what the client sees.
                    'shared_with_client' => (bool) ($data['shared_with_client'] ?? false) && $this->teams->canManage($project, $actor),
                    'uploaded_by' => $actor->getKey(), 'op_id' => $opId, 'version' => 1,
                ])->save();
                $this->audit->record('projects.file_added', $project, new: $this->values($file), actor: $actor, organizationId: $project->organization_id);

                return $file;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    /**
     * @param  array{title?: string, shared_with_client?: bool}  $data
     */
    public function change(Project $project, ProjectFile $file, int $baseVersion, array $data, User $actor): ProjectFile
    {
        return $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $file, $baseVersion, $data, $actor) {
            $this->lockedProject($project);
            $fresh = $this->locked($file, $baseVersion);
            $old = $this->values($fresh);
            if (array_key_exists('title', $data)) {
                $fresh->title = mb_substr(trim($data['title']), 0, 150);
            }
            if (array_key_exists('shared_with_client', $data)) {
                $fresh->shared_with_client = (bool) $data['shared_with_client'];
            }
            if ($fresh->isDirty()) {
                $fresh->version++;
                $fresh->save();
                $this->audit->record($fresh->wasChanged('shared_with_client') ? 'projects.file_shared' : 'projects.file_changed', $project,
                    old: $old, new: $this->values($fresh), actor: $actor, organizationId: $project->organization_id);
            }

            return $fresh;
        });
    }

    public function remove(Project $project, ProjectFile $file, int $baseVersion, User $actor): void
    {
        $path = $this->place->transaction(Organization::query()->findOrFail($project->organization_id), function () use ($project, $file, $baseVersion, $actor) {
            $this->lockedProject($project);
            $fresh = $this->locked($file, $baseVersion);
            $fresh->delete();
            $this->audit->record('projects.file_removed', $project, old: $this->values($fresh), actor: $actor, organizationId: $project->organization_id);

            return $fresh->file_path;
        });
        // After the row is gone (a failed transaction keeps the file).
        Storage::disk('local')->delete($path);
    }

    /** A link that opens the file for a few minutes (routes/web.php of the module). */
    public function link(ProjectFile $file): string
    {
        return URL::temporarySignedRoute('projects.files.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $file->organization_id, 'file' => $file->getKey(),
        ], absolute: false);
    }

    public function recordOpened(ProjectFile $file, ?User $actor): void
    {
        $this->audit->record('projects.file_opened', $file, new: ['project_id' => $file->project_id, 'title' => $file->title],
            actor: $actor, organizationId: $file->organization_id);
    }

    /** A safe name to download under (any script with its vowel signs; no path or quote). */
    public function downloadName(ProjectFile $file): string
    {
        return $this->safeName($file->title).'.'.(self::MIME_TYPES[$file->mime] ?? pathinfo($file->file_path, PATHINFO_EXTENSION));
    }

    /** The content type, when the file is allowed and within the size rule. */
    private function checked(Organization $unit, UploadedFile $upload): string
    {
        $maxMb = (int) $this->rules->get('projects.max_file_mb', $this->contexts->forOrganization($unit));
        if ($upload->getSize() > $maxMb * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => __('projects::projects.validation.file_size', ['max' => $maxMb])]);
        }
        $mime = $this->contentType($upload);
        if ($mime === null) {
            throw ValidationException::withMessages(['file' => __('projects::projects.validation.file_type', ['types' => 'PDF, JPG, PNG, WEBP, DOCX, XLSX, PPTX'])]);
        }

        return $mime;
    }

    private function contentType(UploadedFile $upload): ?string
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (isset(self::MIME_TYPES[$mime]) && ! in_array($mime, self::OFFICE_PARTS, true)) {
            return $mime;
        }
        if (! in_array($mime, ['application/zip', 'application/octet-stream', ...array_values(self::OFFICE_PARTS)], true)) {
            return null;
        }
        $zip = new ZipArchive;
        if ($zip->open($upload->getRealPath(), ZipArchive::RDONLY) !== true) {
            return null;
        }
        $kind = null;
        if ($zip->locateName('[Content_Types].xml') !== false) {
            foreach (self::OFFICE_PARTS as $part => $type) {
                if ($zip->locateName($part) !== false) {
                    $kind = $type;
                    break;
                }
            }
        }
        $zip->close();

        return $kind;
    }

    private function safeName(string $name): string
    {
        return Str::limit(trim((string) preg_replace('/[^\pL\pM\pN ._()-]+/u', '_', $name)), 120, '') ?: 'file';
    }

    private function lockedProject(Project $project): void
    {
        $fresh = $this->place->query(Project::class, Organization::query()->findOrFail($project->organization_id), [$project->organization_id])
            ->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
        if (! $fresh->isOpen()) {
            throw ProjectsException::projectClosed();
        }
    }

    private function locked(ProjectFile $file, int $baseVersion): ProjectFile
    {
        /** @var ProjectFile $fresh */
        $fresh = $this->query($file->organization_id)->whereKey($file->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw ProjectsException::versionConflict();
        }

        return $fresh;
    }

    /**
     * @return Builder<ProjectFile>
     */
    private function query(string $organizationId): Builder
    {
        return ProjectFile::inTenantOf($organizationId)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organizationId);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(ProjectFile $file): array
    {
        return ['file' => $file->getKey(), ...$file->only(['task_id', 'title', 'mime', 'size_bytes', 'shared_with_client'])];
    }
}
