<?php

namespace Modules\DealerNetwork\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\DealerNetwork\Exceptions\DealerNetworkException;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\DealerFile;

/**
 * A dealer's papers: KYC (trade licence, ID), agreement, shop photo. Kept on
 * the private disk, never in public; opened only through a link signed for
 * a few minutes, and every opening is in the audit log. Checked by name and
 * by content (PDF or image; never SVG or HTML) and against the size rule.
 * Removed only before approval; an approved dealer's papers stay.
 */
class DealerFiles
{
    public const TYPES = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
    ];

    public const LINK_MINUTES = 5;

    public function __construct(private Network $network, private AuditLogger $audit) {}

    /** @return Collection<int, DealerFile> */
    public function of(Organization $company, Dealer $dealer): Collection
    {
        return $this->network->query(DealerFile::class, $company)->where('dealer_id', $dealer->getKey())->orderBy('created_at')->get();
    }

    public function find(Organization $company, Dealer $dealer, string $id): DealerFile
    {
        return $this->network->query(DealerFile::class, $company)->where('dealer_id', $dealer->getKey())->whereKey($id)->first()
            ?? throw DealerNetworkException::notFound('file');
    }

    /** @param  array{kind: string, title?: ?string}  $data */
    public function add(Organization $company, Dealer $dealer, UploadedFile $file, array $data, User $actor): DealerFile
    {
        if ($dealer->status === 'closed') {
            throw DealerNetworkException::wrongStatus($dealer->status);
        }
        $type = $this->checkFile($this->network->unit($dealer->unit_id), $file);
        $path = $file->storeAs("dealer-network/{$company->getKey()}/{$dealer->getKey()}", Str::ulid().'.'.$type, 'local');
        $title = trim((string) ($data['title'] ?? '')) ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $saved = new DealerFile;
        $saved->fill([
            'organization_id' => $company->getKey(), 'dealer_id' => $dealer->getKey(), 'kind' => $data['kind'],
            'title' => mb_substr($title, 0, 150) ?: $type, 'file_path' => $path, 'mime' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(), 'uploaded_by' => $actor->getKey(),
        ])->save();
        $this->audit->record('dealer_network.file_added', $saved, new: ['dealer_id' => $dealer->getKey(), 'kind' => $saved->kind, 'title' => $saved->title],
            actor: $actor, organizationId: $company->getKey());

        return $saved;
    }

    public function remove(Organization $company, Dealer $dealer, DealerFile $file, User $actor): void
    {
        if (! in_array($dealer->status, ['prospect', 'pending'], true)) {
            throw DealerNetworkException::wrongStatus($dealer->status);
        }
        Storage::disk('local')->delete($file->file_path);
        $file->delete();
        $this->audit->record('dealer_network.file_removed', $file, old: ['dealer_id' => $dealer->getKey(), 'kind' => $file->kind, 'title' => $file->title],
            actor: $actor, organizationId: $company->getKey());
    }

    /** A link that opens the file for a few minutes (routes/web.php of the module). */
    public function link(DealerFile $file): string
    {
        return URL::temporarySignedRoute('dealer_network.files.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $file->organization_id, 'file' => $file->getKey(),
        ], absolute: false);
    }

    public function recordDownload(DealerFile $file, ?User $actor): void
    {
        $this->audit->record('dealer_network.file_opened', $file, new: ['dealer_id' => $file->dealer_id], actor: $actor, organizationId: $file->organization_id);
    }

    private function checkFile(Organization $unit, UploadedFile $file): string
    {
        $maxKb = (int) $this->network->rule('file_max_kb', $unit);
        $type = mb_strtolower($file->getClientOriginalExtension());
        $type = $type === 'jpeg' ? 'jpg' : $type;
        if (! isset(self::TYPES[$type]) || ! in_array($file->getMimeType(), self::TYPES[$type], true)) {
            throw ValidationException::withMessages(['file' => __('dealer_network::dealer_network.validation.file_type', ['types' => strtoupper(implode(', ', array_keys(self::TYPES)))])]);
        }
        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('dealer_network::dealer_network.validation.file_size', ['max' => $maxKb])]);
        }

        return $type;
    }
}
