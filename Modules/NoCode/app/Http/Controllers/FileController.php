<?php

namespace Modules\NoCode\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\NoCode\Http\Requests\FileRequest;
use Modules\NoCode\Models\AttachedFile;
use Modules\NoCode\Models\Record;
use Modules\NoCode\Runtime\Apps;
use Modules\NoCode\Runtime\Files;
use Modules\NoCode\Runtime\Records;
use Modules\NoCode\Runtime\Workspace;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Papers on a no-code record (VB-5c-2), in a generated module's API shape:
 * listed and opened (a short-lived signed link) with "{app}.view"; added
 * and removed with "{app}.manage", never while the record's state locks it.
 * The app must be installed and on, the record at the unit or below.
 */
class FileController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(private Apps $apps, private Records $records, private Files $files, private AuditLogger $audit) {}

    public function index(string $organization, string $app, string $entity, string $record): JsonResponse
    {
        [$workspace, $found] = $this->open($organization, $app, $entity, $record, 'view');

        return response()->json(['data' => $this->files->of($workspace, $found)->map(fn (AttachedFile $file) => Files::present($file))->values()]);
    }

    public function link(string $organization, string $app, string $entity, string $record, string $file): JsonResponse
    {
        [$workspace, $found] = $this->open($organization, $app, $entity, $record, 'view');

        return response()->json(['data' => [
            'url' => $this->files->link($this->files->find($workspace, $found, $file)), 'expires_in_minutes' => Files::LINK_MINUTES,
        ]]);
    }

    public function store(FileRequest $request, string $organization, string $app, string $entity, string $record): JsonResponse
    {
        [$workspace, $found] = $this->open($organization, $app, $entity, $record, 'manage');
        $saved = $this->files->add($workspace, $found, $request->file('file'), $request->validated('title'), $request->user());

        return response()->json(['data' => Files::present($saved)], 201);
    }

    public function destroy(Request $request, string $organization, string $app, string $entity, string $record, string $file): Response
    {
        [$workspace, $found] = $this->open($organization, $app, $entity, $record, 'manage');
        $this->files->remove($workspace, $found, $this->files->find($workspace, $found, $file), $request->user());

        return response()->noContent();
    }

    /** Only through a short-lived signed link from link(). */
    public function download(Request $request, string $organization, string $file): StreamedResponse
    {
        $found = AttachedFile::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($file)->first();
        abort_if($found === null || ! Storage::disk('local')->exists($found->file_path), 404);
        $this->audit->record("{$found->app_key}.file_opened", $found, new: ['entity' => $found->entity, 'record_id' => $found->record_id],
            actor: $request->user(), organizationId: $found->organization_id);
        // A safe file name (titles may hold any script or quote).
        $name = (Str::slug($found->title) ?: 'file').'.'.pathinfo($found->file_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($found->file_path, $name, [
            'Content-Type' => $found->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{0: Workspace, 1: Record} */
    private function open(string $organization, string $app, string $entity, string $record, string $permission): array
    {
        $workspace = $this->apps->open($this->findVisible($organization), $app, $entity);
        $this->files->block($workspace);
        $found = $this->records->find($workspace, $record);
        Gate::authorize($workspace->permission($permission), $workspace->unit);
        if ($permission === 'manage') {
            $workspace->assertWritable();
        }

        return [$workspace, $found];
    }
}
