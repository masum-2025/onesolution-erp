<?php

namespace Modules\Library\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Models\Ebook;

/**
 * E-books: a PDF or EPUB (checked by its content, size by rule
 * library.ebook_max_kb) with a title per language and an optional cover,
 * for everyone or (Education on) one class and subject. Files are kept
 * privately and opened through a short-lived signed link made only after
 * the person's access was checked: staff with library.view, a student (or
 * guardian) for the student's own class and the open shelf.
 */
class Ebooks
{
    /** @var array<string, string> */
    public const FILE_TYPES = ['application/pdf' => 'pdf', 'application/epub+zip' => 'epub'];

    public function __construct(
        private Place $place,
        private People $people,
        private Catalogue $catalogue,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  title, authors, edition, language, level_id, subject_id, is_active, base_version
     */
    public function save(Organization $company, Organization $unit, ?Ebook $ebook, array $data, ?UploadedFile $file, User $actor): Ebook
    {
        if ($ebook === null && $file === null) {
            throw LibraryException::invalid('file_required', 'file');
        }
        $this->checkPlace($company, $data);
        $stored = $file === null ? null : $this->storeFile($company, $unit, $file);

        try {
            return $this->place->transaction($company, function () use ($company, $ebook, $data, $stored, $actor) {
                $creating = $ebook === null;
                if (! $creating) {
                    $ebook = $this->catalogue->locked(Ebook::class, $company, $ebook->getKey(), (int) ($data['base_version'] ?? 0));
                }
                $ebook ??= new Ebook(['organization_id' => $company->getKey(), 'created_by' => $actor->getKey(), 'version' => 0]);
                $oldFile = $ebook->file_path;
                $ebook->fill(array_intersect_key($data, array_flip(['authors', 'edition', 'language', 'level_id', 'subject_id', 'is_active'])));
                if (array_key_exists('title', $data)) {
                    $ebook->putTexts('title', array_filter($data['title'], fn ($text) => trim((string) $text) !== ''));
                }
                if ($stored !== null) {
                    $ebook->forceFill(['file_path' => $stored[0], 'file_mime' => $stored[1], 'file_bytes' => $stored[2]]);
                }
                $ebook->forceFill(['search_text' => Catalogue::searchText([...$ebook->texts('title'), $ebook->authors]), 'version' => $ebook->version + 1])->save();
                if ($stored !== null && $oldFile !== null) {
                    Storage::disk('local')->delete($oldFile);
                }
                $this->audit->record($creating ? 'library.ebook_created' : 'library.ebook_updated', $ebook,
                    new: $ebook->only(['level_id', 'subject_id', 'is_active', 'file_bytes']), actor: $actor, organizationId: $company->getKey());

                return $ebook;
            });
        } catch (\Throwable $exception) {
            if ($stored !== null) {
                Storage::disk('local')->delete($stored[0]);
            }
            throw $exception;
        }
    }

    public function setCover(Organization $company, Organization $unit, Ebook $ebook, UploadedFile $upload, User $actor): Ebook
    {
        [$path, $mime] = $this->catalogue->storeImage($company, $unit, $upload, 'ebook-covers');
        $old = $ebook->cover_path;
        $ebook->forceFill(['cover_path' => $path, 'cover_mime' => $mime, 'version' => $ebook->version + 1])->save();
        if ($old !== null) {
            Storage::disk('local')->delete($old);
        }
        $this->audit->record('library.cover_set', $ebook, actor: $actor, organizationId: $company->getKey());

        return $ebook;
    }

    public function remove(Organization $company, Ebook $ebook, int $baseVersion, User $actor): void
    {
        $this->place->transaction($company, function () use ($company, $ebook, $baseVersion, $actor) {
            $ebook = $this->catalogue->locked(Ebook::class, $company, $ebook->getKey(), $baseVersion);
            $ebook->delete();
            Storage::disk('local')->delete(array_filter([$ebook->file_path, $ebook->cover_path]));
            $this->audit->record('library.ebook_removed', $ebook, old: ['title' => $ebook->texts('title')], actor: $actor, organizationId: $company->getKey());
        });
    }

    /**
     * What a student (of a class) may read: the open shelf and their class's books.
     *
     * @return Builder<Ebook>
     */
    public function forLevel(Organization $company, ?string $levelId): Builder
    {
        return $this->place->query(Ebook::class, $company)->where('is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('level_id')->when($levelId !== null, fn ($or) => $or->orWhere('level_id', $levelId)));
    }

    /** A short-lived signed link to read or download the file. */
    public function fileUrl(Ebook $ebook): string
    {
        return URL::temporarySignedRoute('library.files.show', now()->addMinutes(Catalogue::LINK_MINUTES), [
            'organization' => $ebook->organization_id, 'kind' => 'ebook', 'id' => $ebook->getKey(),
        ], absolute: false);
    }

    /** @param  array<string, mixed>  $data */
    private function checkPlace(Organization $company, array $data): void
    {
        $levelId = $data['level_id'] ?? null;
        $subjectId = $data['subject_id'] ?? null;
        if ($levelId === null && $subjectId === null) {
            return;
        }
        if (! $this->people->educationOn($company)) {
            throw LibraryException::moduleOff('education');
        }
        $academic = app(AcademicDirectory::class);
        if ($levelId !== null && $academic->level($company, $levelId) === null) {
            throw LibraryException::invalid('level_not_found', 'level_id');
        }
        if ($subjectId !== null && $academic->subjects($company, [$subjectId]) === []) {
            throw LibraryException::invalid('subject_not_found', 'subject_id');
        }
    }

    /** @return array{0: string, 1: string, 2: int} Path, type, bytes. */
    private function storeFile(Organization $company, Organization $unit, UploadedFile $file): array
    {
        $maxKb = (int) $this->rules->get('library.ebook_max_kb', $this->contexts->forOrganization($unit));
        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('library::library.validation.file_size', ['max' => $maxKb])]);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if ($mime === 'application/zip' && str_ends_with(strtolower($file->getClientOriginalName()), '.epub')) {
            $mime = 'application/epub+zip';
        }
        if (! isset(self::FILE_TYPES[$mime])) {
            throw LibraryException::badFile();
        }

        return [(string) $file->storeAs("library/{$company->getKey()}/ebooks", Str::ulid().'.'.self::FILE_TYPES[$mime], 'local'), $mime, (int) $file->getSize()];
    }
}
