<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\LcPermit;
use Modules\FactoryErp\Models\LetterOfCredit;

/**
 * Papers a country wants for an export L/C (Bangladesh: UD, UP; which
 * ones come from rule factory_erp.export_permit_types): number, date,
 * value, and a scan (PDF, JPG, PNG up to rule factory_erp.permit_file_max_kb)
 * kept outside public storage, opened through a short-lived signed link.
 * Added and removed while the L/C is open; every step is audited.
 */
class LcPermits
{
    private const LINK_MINUTES = 5;

    /** File kind => content types it may have. */
    private const FILE_TYPES = ['pdf' => ['application/pdf'], 'jpg' => ['image/jpeg'], 'png' => ['image/png']];

    public function __construct(private Floor $floor, private BackToBackLcs $btbs, private AuditLogger $audit) {}

    /** @return Collection<int, LcPermit> */
    public function of(Organization $company, string $lcId): Collection
    {
        return $this->floor->query(LcPermit::class, $company)->where('lc_id', $lcId)->orderBy('type')->orderBy('issued_on')->get();
    }

    /** @return list<string> */
    public function types(Organization $unit): array
    {
        return array_values((array) $this->btbs->rule('export_permit_types', $unit));
    }

    public function maxKb(Organization $unit): int
    {
        return (int) $this->btbs->rule('permit_file_max_kb', $unit);
    }

    /** @param  array{type: string, number: string, issued_on: string, value_minor?: int|null, note?: string|null}  $data */
    public function add(Organization $company, Organization $unit, LetterOfCredit $lc, array $data, ?UploadedFile $file, User $actor): LcPermit
    {
        if ($lc->status !== 'open') {
            throw FactoryException::wrongStatus();
        }
        if (! in_array($data['type'], $this->types($unit), true)) {
            throw ValidationException::withMessages(['type' => __('factory_erp::factory.validation.permit_type')]);
        }
        $number = trim($data['number']);
        if ($this->floor->query(LcPermit::class, $company)->where('lc_id', $lc->getKey())->where('type', $data['type'])->where('number', $number)->exists()) {
            throw ValidationException::withMessages(['number' => __('factory_erp::factory.validation.code_taken')]);
        }
        $kind = $file === null ? null : $this->checkFile($unit, $file);

        $permit = new LcPermit;
        $permit->fill([
            'organization_id' => $company->getKey(), 'lc_id' => $lc->getKey(), 'type' => $data['type'], 'number' => $number, 'issued_on' => $data['issued_on'],
            'value_minor' => $data['value_minor'] ?? null, 'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(),
        ]);
        if ($file !== null) {
            $permit->fill([
                'file_path' => $file->storeAs("factory/{$company->getKey()}/lc-permits/{$lc->getKey()}", Str::ulid().'.'.$kind, 'local'),
                'mime' => (string) $file->getMimeType(), 'size_bytes' => (int) $file->getSize(),
            ]);
        }
        $this->floor->transaction($company, fn () => $permit->save());
        $this->audit->record('factory_erp.lc_permit_added', $permit, new: ['lc' => $lc->number, 'type' => $permit->type, 'number' => $permit->number, 'file' => $file !== null],
            actor: $actor, organizationId: $company->getKey());

        return $permit;
    }

    public function remove(Organization $company, LetterOfCredit $lc, LcPermit $permit, User $actor): void
    {
        if ($lc->status !== 'open') {
            throw FactoryException::wrongStatus();
        }
        $this->floor->transaction($company, fn () => $permit->delete());
        if ($permit->file_path !== null) {
            Storage::disk('local')->delete($permit->file_path);
        }
        $this->audit->record('factory_erp.lc_permit_removed', $permit, old: ['lc' => $lc->number, 'type' => $permit->type, 'number' => $permit->number],
            actor: $actor, organizationId: $company->getKey());
    }

    /** A link that opens the scan for a few minutes (routes/web.php of the module). */
    public function link(LcPermit $permit): string
    {
        return URL::temporarySignedRoute('factory_erp.permits.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $permit->organization_id, 'permit' => $permit->getKey(),
        ], absolute: false);
    }

    public function recordDownload(LcPermit $permit, ?User $actor): void
    {
        $this->audit->record('factory_erp.lc_permit_opened', $permit, new: ['lc_id' => $permit->lc_id, 'type' => $permit->type], actor: $actor, organizationId: $permit->organization_id);
    }

    /** The file's kind: name and content both PDF, JPG or PNG, and not too big (also for export document scans). */
    public function checkFile(Organization $unit, UploadedFile $file): string
    {
        $maxKb = $this->maxKb($unit);
        $kind = mb_strtolower($file->getClientOriginalExtension());
        $kind = $kind === 'jpeg' ? 'jpg' : $kind;
        if (! in_array($file->getMimeType(), self::FILE_TYPES[$kind] ?? [], true) || $file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('factory_erp::factory.validation.permit_file', ['max' => $maxKb])]);
        }

        return $kind;
    }
}
