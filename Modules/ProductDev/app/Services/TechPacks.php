<?php

namespace Modules\ProductDev\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Models\TechPack;
use Modules\ProductDev\Models\TechPackFile;

/**
 * A style's tech packs, version by version: one draft at a time per style,
 * its spec sheet and files changed while a draft; released = read-only and
 * the style's earlier released one superseded. Files are checked against
 * the rules at the tech pack's unit (kinds by name AND content, size),
 * stored on the private disk under the company, opened only through a
 * short-lived signed link; every step is audited.
 */
class TechPacks
{
    /** File kinds the rule may allow, and what their content may be. SVG and HTML never (they run scripts). */
    public const FILE_TYPES = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'dxf' => ['image/vnd.dxf', 'application/dxf', 'image/x-dxf', 'text/plain'],
    ];

    public const LINK_MINUTES = 5;

    public function __construct(
        private Workshop $workshop,
        private StyleCosting $styles,
        private AuditLogger $audit,
    ) {}

    /** @return Collection<int, TechPack> Newest version first. */
    public function of(Organization $company, string $styleId): Collection
    {
        return $this->workshop->query(TechPack::class, $company)->where('style_id', $styleId)->orderByDesc('version_no')->get();
    }

    /** @return Collection<int, TechPackFile> */
    public function files(Organization $company, array $techPackIds): Collection
    {
        return $this->workshop->query(TechPackFile::class, $company)->whereIn('tech_pack_id', $techPackIds)->orderBy('created_at')->get();
    }

    /**
     * A new draft version at the unit, starting from the last version's specs
     * unless new ones are given; the same op id again returns the same one.
     *
     * @param  array<string, mixed>  $data  Validated by TechPackRequest.
     */
    public function create(Organization $company, Organization $unit, string $styleId, array $data, User $actor): TechPack
    {
        if (! empty($data['op_id']) && ($done = $this->workshop->query(TechPack::class, $company)->where('op_id', $data['op_id'])->first()) !== null) {
            return $done;
        }
        $this->styleOf($company, $styleId);

        return $this->workshop->transaction($company, function () use ($company, $unit, $styleId, $data, $actor) {
            $versions = $this->workshop->query(TechPack::class, $company)->where('style_id', $styleId)->orderByDesc('version_no')->lockForUpdate()->get();
            if (($draft = $versions->firstWhere('status', 'draft')) !== null) {
                throw ProductDevException::openDraft($draft->version_no);
            }
            $last = $versions->first();
            $pack = new TechPack;
            $pack->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'style_id' => $styleId,
                'version_no' => ($last?->version_no ?? 0) + 1, 'status' => 'draft',
                'specs' => array_key_exists('specs', $data) ? $data['specs'] : $last?->specs,
                'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ])->save();
            $this->audit->record('product_dev.tech_pack_created', $pack, new: $this->values($pack), actor: $actor, organizationId: $company->getKey());

            return $pack;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Organization $company, TechPack $pack, int $baseVersion, array $data, User $actor): TechPack
    {
        return $this->workshop->transaction($company, function () use ($company, $pack, $baseVersion, $data, $actor) {
            $pack = $this->workshop->locked($company, $pack, $baseVersion, ['draft']);
            $old = $this->values($pack);
            $pack->fill(array_intersect_key($data, array_flip(['specs', 'note'])));
            $pack->version++;
            $pack->save();
            $this->audit->record('product_dev.tech_pack_updated', $pack, old: $old, new: $this->values($pack), actor: $actor, organizationId: $company->getKey());

            return $pack;
        });
    }

    /** Read-only from now on; the style's earlier released version is superseded. */
    public function release(Organization $company, TechPack $pack, int $baseVersion, User $actor): TechPack
    {
        return $this->workshop->transaction($company, function () use ($company, $pack, $baseVersion, $actor) {
            $pack = $this->workshop->locked($company, $pack, $baseVersion, ['draft']);
            $this->workshop->query(TechPack::class, $company)->where('style_id', $pack->style_id)->where('status', 'released')->lockForUpdate()->get()
                ->each(fn (TechPack $earlier) => $earlier->forceFill(['status' => 'superseded', 'version' => $earlier->version + 1])->save());
            $pack->forceFill(['status' => 'released', 'released_by' => $actor->getKey(), 'released_at' => now(), 'version' => $pack->version + 1])->save();
            $this->audit->record('product_dev.tech_pack_released', $pack, new: $this->values($pack), actor: $actor, organizationId: $company->getKey());

            return $pack;
        });
    }

    /** @param  array{kind: string, title?: string|null}  $data */
    public function addFile(Organization $company, TechPack $pack, UploadedFile $file, array $data, User $actor): TechPackFile
    {
        $pack = $this->workshop->query(TechPack::class, $company)->whereKey($pack->getKey())->firstOrFail();
        if ($pack->status !== 'draft') {
            throw ProductDevException::wrongStatus($pack->status);
        }
        $unit = $this->workshop->unit($pack->unit_id);
        $type = $this->checkFile($unit, $file);

        $path = $file->storeAs("product-dev/{$company->getKey()}/{$pack->getKey()}", Str::ulid().'.'.$type, 'local');
        $title = trim((string) ($data['title'] ?? '')) ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $saved = new TechPackFile;
        $saved->fill([
            'organization_id' => $company->getKey(), 'tech_pack_id' => $pack->getKey(), 'kind' => $data['kind'],
            'title' => mb_substr($title, 0, 150) ?: $type, 'file_path' => $path, 'mime' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(), 'uploaded_by' => $actor->getKey(),
        ])->save();
        $this->audit->record('product_dev.tech_pack_file_added', $saved, new: ['tech_pack_id' => $pack->getKey(), 'kind' => $saved->kind, 'title' => $saved->title],
            actor: $actor, organizationId: $company->getKey());

        return $saved;
    }

    /** Removed while the tech pack is a draft; released files stay. */
    public function removeFile(Organization $company, TechPack $pack, TechPackFile $file, User $actor): void
    {
        $pack = $this->workshop->query(TechPack::class, $company)->whereKey($pack->getKey())->firstOrFail();
        if ($pack->status !== 'draft') {
            throw ProductDevException::wrongStatus($pack->status);
        }
        Storage::disk('local')->delete($file->file_path);
        $file->delete();
        $this->audit->record('product_dev.tech_pack_file_removed', $file, old: ['tech_pack_id' => $pack->getKey(), 'kind' => $file->kind, 'title' => $file->title],
            actor: $actor, organizationId: $company->getKey());
    }

    /** A link that opens the file for a few minutes (routes/web.php of the module). */
    public function link(TechPackFile $file): string
    {
        return URL::temporarySignedRoute('product_dev.files.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $file->organization_id, 'file' => $file->getKey(),
        ], absolute: false);
    }

    public function recordDownload(TechPackFile $file, ?User $actor): void
    {
        $this->audit->record('product_dev.tech_pack_file_opened', $file, new: ['tech_pack_id' => $file->tech_pack_id], actor: $actor, organizationId: $file->organization_id);
    }

    /** @return array<string, mixed> The style, or 404 when not the company's. */
    public function styleOf(Organization $company, string $styleId): array
    {
        return $this->styles->style($company, $styleId) ?? throw ProductDevException::notFound('style');
    }

    /** @return list<string> The kinds of files allowed at the unit (rule product_dev.file_types). */
    public function fileTypes(Organization $unit): array
    {
        return array_values(array_intersect(array_keys(self::FILE_TYPES), (array) $this->workshop->rule('file_types', $unit)));
    }

    /** The file's kind: its name and its content both of a kind allowed at the unit, and not too big. */
    private function checkFile(Organization $unit, UploadedFile $file): string
    {
        $allowed = $this->fileTypes($unit);
        $maxKb = (int) $this->workshop->rule('file_max_kb', $unit);
        $type = mb_strtolower($file->getClientOriginalExtension());
        $type = $type === 'jpeg' ? 'jpg' : $type;
        if (! in_array($type, $allowed, true) || ! in_array($file->getMimeType(), self::FILE_TYPES[$type] ?? [], true)) {
            throw ValidationException::withMessages(['file' => __('product_dev::product_dev.validation.file_type', ['types' => strtoupper(implode(', ', $allowed))])]);
        }
        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('product_dev::product_dev.validation.file_size', ['max' => $maxKb])]);
        }

        return $type;
    }

    /** @return array<string, mixed> */
    private function values(TechPack $pack): array
    {
        return [
            'style_id' => $pack->style_id, 'version_no' => $pack->version_no, 'status' => $pack->status,
            'points' => count((array) ($pack->specs['points'] ?? [])), 'note' => $pack->note,
        ];
    }
}
