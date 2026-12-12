<?php

namespace Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Exceptions\OrganizationAccessDenied;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Http\Controllers\Concerns\FindsWorkplace;
use Modules\Projects\Http\Requests\FileRequest;
use Modules\Projects\Http\Requests\VersionRequest;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\ProjectFile;
use Modules\Projects\Services\ProjectBook;
use Modules\Projects\Services\ProjectFiles;
use Modules\Projects\Services\Tasks;
use Modules\Projects\Services\Teams;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files on a project and its tasks (PJ-5). Everyone who sees the project
 * sees its files and opens them through a short signed link; who runs its
 * tasks adds, renames, shares and removes them; a task's people add files
 * to their task and change their own. Only the list goes to the browser's
 * offline store, never a file.
 */
class FileController extends Controller
{
    use FindsWorkplace;

    public function __construct(
        private ProjectBook $projects,
        private ProjectFiles $files,
        private Tasks $tasks,
        private Teams $teams,
    ) {}

    public function index(Request $request, string $organization, string $project): JsonResponse
    {
        $request->validate(['task' => ['nullable', 'string', 'size:26']]);
        $found = $this->seen($organization, $project, $request->user());
        $task = $request->filled('task') ? $this->tasks->find($found, $request->string('task')->toString()) : null;
        $writes = app(CurrentContext::class)->canWriteTo($found->organization_id);

        return response()->json(['data' => $this->listed($found, $this->files->of($found, $task?->getKey()), $request->user()), 'meta' => ['can' => [
            'add' => $writes && $this->files->canAdd($found, $task, $request->user()),
            'share' => $writes && $this->files->canShare($found, $request->user()),
        ]]]);
    }

    public function store(FileRequest $request, string $organization, string $project): JsonResponse
    {
        $found = $this->written($organization, $project, $request->user());
        $task = $request->validated('task_id') === null ? null : $this->tasks->find($found, $request->validated('task_id'));
        if (! $this->files->canAdd($found, $task, $request->user())) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }
        $file = $this->files->add($found, $task, $request->file('file'), $request->safe()->except(['file', 'task_id']), $request->user());

        return response()->json(['data' => $this->listed($found, collect([$file]), $request->user())[0]], 201);
    }

    public function update(FileRequest $request, string $organization, string $project, string $file): JsonResponse
    {
        $found = $this->written($organization, $project, $request->user());
        $kept = $this->files->find($found, $file);
        $data = $request->safe()->only(['title', 'shared_with_client']);
        if (! $this->files->canChange($found, $kept, $request->user())
            || (array_key_exists('shared_with_client', $data) && ! $this->files->canShare($found, $request->user()))) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }
        $changed = $this->files->change($found, $kept, (int) $request->validated('base_version'), $data, $request->user());

        return response()->json(['data' => $this->listed($found, collect([$changed]), $request->user())[0]]);
    }

    public function destroy(VersionRequest $request, string $organization, string $project, string $file): JsonResponse
    {
        $found = $this->written($organization, $project, $request->user());
        $kept = $this->files->find($found, $file);
        if (! $this->files->canChange($found, $kept, $request->user())) {
            throw new AuthorizationException(__('tenancy.errors.forbidden'));
        }
        $this->files->remove($found, $kept, (int) $request->validated('base_version'), $request->user());

        return response()->json(null, 204);
    }

    /** A link that opens the file for a few minutes. */
    public function link(Request $request, string $organization, string $project, string $file): JsonResponse
    {
        $found = $this->seen($organization, $project, $request->user());

        return response()->json(['data' => ['url' => $this->files->link($this->files->find($found, $file)), 'minutes' => ProjectFiles::LINK_MINUTES]]);
    }

    /** Through the signed link only (routes/web.php); nothing while Projects is off there. */
    public function download(Request $request, string $organization, string $file): StreamedResponse
    {
        $found = ProjectFile::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($file)->first();
        $unit = $found === null ? null : Organization::query()->find($found->organization_id);
        abort_if($unit === null || ! app(ModuleResolver::class)->isEnabled('projects', $unit) || ! Storage::disk('local')->exists($found->file_path), 404);
        $this->files->recordOpened($found, $request->user());

        return Storage::disk('local')->download($found->file_path, $this->files->downloadName($found), [
            'Content-Type' => $found->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  Collection<int, ProjectFile>  $files
     * @return list<array<string, mixed>>
     */
    private function listed(Project $project, Collection $files, User $user): array
    {
        $names = User::query()->whereIn('id', $files->pluck('uploaded_by')->filter()->unique()->values())->pluck('name', 'id');
        $writes = app(CurrentContext::class)->canWriteTo($project->organization_id);
        $shares = $writes && $this->files->canShare($project, $user);

        return $files->map(fn (ProjectFile $file) => [
            'id' => $file->getKey(),
            'project_id' => $file->project_id,
            'task_id' => $file->task_id,
            'title' => $file->title,
            'mime' => $file->mime,
            'type' => ProjectFiles::MIME_TYPES[$file->mime] ?? null,
            'size_bytes' => $file->size_bytes,
            'shared_with_client' => $file->shared_with_client,
            'uploaded_by' => ['id' => $file->uploaded_by, 'name' => $names[$file->uploaded_by] ?? null],
            'created_at' => $file->created_at?->toIso8601String(),
            'version' => $file->version,
            'can' => [
                'edit' => $writes && $this->files->canChange($project, $file, $user),
                'share' => $shares,
                'remove' => $writes && $this->files->canChange($project, $file, $user),
            ],
        ])->values()->all();
    }

    /** A project the person sees (projects.view, or on its team). */
    private function seen(string $organization, string $project, User $user): Project
    {
        $unit = $this->unitWithAny($organization, ['projects.view', 'projects.work']);
        $found = $this->projects->find($unit, $project);
        if (! $this->teams->canSee($unit, $found, $user)) {
            throw ProjectsException::projectNotFound();
        }

        return $found;
    }

    /** Seen, and written from its own unit or above it. */
    private function written(string $organization, string $project, User $user): Project
    {
        $found = $this->seen($organization, $project, $user);
        if (! app(CurrentContext::class)->canWriteTo($found->organization_id)) {
            throw OrganizationAccessDenied::writeOutsideScope();
        }
        // A closed project keeps its files; say so instead of a bare "not allowed".
        if (! $found->isOpen()) {
            throw ProjectsException::projectClosed();
        }

        return $found;
    }
}
