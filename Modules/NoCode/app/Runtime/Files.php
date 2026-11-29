<?php

namespace Modules\NoCode\Runtime;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\AttachedFile;
use Modules\NoCode\Models\Record;

/**
 * Papers on no-code records (VB-5c-2), as a generated module keeps them:
 * on the private disk, never in public; opened only through a link signed
 * for a few minutes, each opening audited. Checked by name and by content
 * (PDF or image; never SVG or HTML), against the size rule
 * nocode.{app}.file_max_kb at the record's unit and the most a record may
 * hold (the blueprint's max_files). Not added or removed while the
 * record's workflow state locks it.
 */
class Files
{
    public const TYPES = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
    ];

    public const LINK_MINUTES = 5;

    public function __construct(
        private Records $records,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /** The entity's attachments block; an entity without one has no papers. */
    public function block(Workspace $workspace): array
    {
        return $workspace->entity['blocks']['attachments'] ?? throw NoCodeException::noFiles();
    }

    /** @return Collection<int, AttachedFile> */
    public function of(Workspace $workspace, Record $record): Collection
    {
        return $this->records->store(AttachedFile::class, $workspace->company)->where('app_key', $workspace->app())
            ->where('entity', $workspace->entityName())->where('record_id', $record->getKey())->orderBy('created_at')->orderBy('id')->get();
    }

    public function find(Workspace $workspace, Record $record, string $id): AttachedFile
    {
        return $this->of($workspace, $record)->firstWhere('id', $id) ?? throw NoCodeException::fileNotFound();
    }

    public function add(Workspace $workspace, Record $record, UploadedFile $file, ?string $title, User $actor): AttachedFile
    {
        $max = (int) $this->block($workspace)['max_files'];
        $this->refuseLocked($workspace, $record);
        $type = $this->check($workspace, $record, $file);
        if ($this->of($workspace, $record)->count() >= $max) {
            throw ValidationException::withMessages(['file' => __('nocode::nocode.errors.too_many_files', ['max' => $max])]);
        }
        $company = $workspace->company;
        $path = $file->storeAs("nocode/{$company->getKey()}/{$workspace->app()}/{$workspace->entityName()}/{$record->getKey()}", Str::ulid().'.'.$type, 'local');
        $title = trim((string) $title) ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $saved = new AttachedFile;
        $saved->fill([
            'organization_id' => $company->getKey(), 'app_key' => $workspace->app(), 'entity' => $workspace->entityName(), 'record_id' => $record->getKey(),
            'title' => mb_substr($title, 0, 150) ?: $type, 'file_path' => $path, 'mime' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(), 'uploaded_by' => $actor->getKey(),
        ])->save();
        $this->audit->record("{$workspace->app()}.file_added", $saved, new: ['entity' => $workspace->entityName(), 'record_id' => $record->getKey(), 'title' => $saved->title],
            actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);

        return $saved;
    }

    public function remove(Workspace $workspace, Record $record, AttachedFile $file, User $actor): void
    {
        $this->refuseLocked($workspace, $record);
        Storage::disk('local')->delete($file->file_path);
        $file->delete();
        $this->audit->record("{$workspace->app()}.file_removed", $file, old: ['entity' => $file->entity, 'record_id' => $file->record_id, 'title' => $file->title],
            actor: $actor, organizationId: $workspace->company->getKey(), partnerId: $workspace->company->partner_id);
    }

    /** A link that opens the file for a few minutes (routes/web.php). */
    public function link(AttachedFile $file): string
    {
        return URL::temporarySignedRoute('nocode.files.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $file->organization_id, 'file' => $file->getKey(),
        ], absolute: false);
    }

    /** @return array<string, mixed> */
    public static function present(AttachedFile $file): array
    {
        return [
            'id' => $file->getKey(), 'title' => $file->title, 'mime' => $file->mime, 'size_bytes' => $file->size_bytes,
            'created_at' => $file->created_at?->toIso8601String(),
        ];
    }

    /** Papers follow the workflow's locked states (not approval's kept ones), as in a generated module. */
    private function refuseLocked(Workspace $workspace, Record $record): void
    {
        $locked = $workspace->entity['blocks']['workflow']['locked'] ?? [];
        if ($record->status !== null && in_array($record->status, $locked, true)) {
            throw NoCodeException::locked($record->status);
        }
    }

    private function check(Workspace $workspace, Record $record, UploadedFile $file): string
    {
        $unit = Organization::query()->find($record->unit_id) ?? $workspace->unit;
        $maxKb = (int) $this->rules->get(RuntimeApps::ruleKey($workspace->app(), 'file_max_kb'), $this->contexts->forOrganization($unit));
        $type = mb_strtolower($file->getClientOriginalExtension());
        $type = $type === 'jpeg' ? 'jpg' : $type;
        if (! isset(self::TYPES[$type]) || ! in_array($file->getMimeType(), self::TYPES[$type], true)) {
            throw ValidationException::withMessages(['file' => __('nocode::nocode.errors.file_type', ['types' => strtoupper(implode(', ', array_keys(self::TYPES)))])]);
        }
        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('nocode::nocode.errors.file_size', ['max' => $maxKb])]);
        }

        return $type;
    }
}
