<?php

namespace Modules\Library\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\Digits;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Models\Book;
use Modules\Library\Models\Copy;
use Modules\Library\Models\Loan;

/**
 * The catalogue: books (title per language, price in minor units and the
 * company's currency, a cover kept privately) and their copies. Every copy
 * gets the next accession number of the company, or the number from the
 * library's own register when one is given; a printed barcode is optional.
 * A copy is found at the desk by either. A book or copy that was ever lent
 * is kept (withdraw it instead), so loan history stays whole.
 */
class Catalogue
{
    /** Minutes a cover or e-book link works. */
    public const LINK_MINUTES = 60;

    /** Copies added in one go. */
    public const MAX_COPIES = 200;

    /** @var array<string, string> */
    public const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** States a person may set by hand (on_loan comes only from the desk). */
    public const SETTABLE = ['available', 'damaged', 'lost', 'withdrawn'];

    public function __construct(
        private Place $place,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveBook(Organization $company, Organization $unit, ?Book $book, array $data, User $actor): Book
    {
        return $this->place->transaction($company, function () use ($company, $unit, $book, $data, $actor) {
            $creating = $book === null;
            if (! $creating) {
                $book = $this->locked(Book::class, $company, $book->getKey(), (int) ($data['base_version'] ?? 0));
            }
            $book ??= new Book(['organization_id' => $company->getKey(), 'created_by' => $actor->getKey(), 'version' => 0]);
            $old = $creating ? [] : $book->only(['authors', 'isbn', 'price_minor', 'is_active']);
            $book->fill(array_intersect_key($data, array_flip(['authors', 'isbn', 'publisher', 'edition', 'language', 'subject', 'shelf', 'price_minor', 'is_active'])));
            if (array_key_exists('isbn', $data)) {
                $book->isbn = $data['isbn'] === null ? null : (string) preg_replace('/[^0-9X]/', '', strtoupper(Digits::latin((string) $data['isbn'])));
            }
            if (array_key_exists('price_minor', $data)) {
                $book->currency = $data['price_minor'] === null ? null : ($this->place->currency($company) ?? throw LibraryException::invalid('no_currency', 'price_minor'));
            }
            if (array_key_exists('title', $data)) {
                $book->putTexts('title', array_filter($data['title'], fn ($text) => trim((string) $text) !== ''));
            }
            $book->forceFill(['search_text' => self::searchText([...$book->texts('title'), $book->authors, $book->isbn]), 'version' => $book->version + 1])->save();
            if ($creating && (int) ($data['copies'] ?? 0) + count($data['accession_nos'] ?? []) > 0) {
                $this->addCopies($company, $unit, $book, $data, $actor);
            }
            $this->audit->record($creating ? 'library.book_created' : 'library.book_updated', $book, old: $old,
                new: $book->only(['authors', 'isbn', 'price_minor', 'is_active']), actor: $actor, organizationId: $company->getKey());

            return $book;
        });
    }

    public function removeBook(Organization $company, Book $book, int $baseVersion, User $actor): void
    {
        $this->place->transaction($company, function () use ($company, $book, $baseVersion, $actor) {
            $book = $this->locked(Book::class, $company, $book->getKey(), $baseVersion);
            if ($this->place->query(Loan::class, $company)->where('book_id', $book->getKey())->exists()) {
                throw LibraryException::inUse('book');
            }
            $this->place->query(Copy::class, $company)->where('book_id', $book->getKey())->delete();
            $book->delete();
            if ($book->cover_path !== null) {
                Storage::disk('local')->delete($book->cover_path);
            }
            $this->audit->record('library.book_removed', $book, old: ['title' => $book->texts('title')], actor: $actor, organizationId: $company->getKey());
        });
    }

    /**
     * New copies of a book at a unit: "copies" new numbers, or the given
     * accession numbers (with barcodes in the same order, when printed).
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Copy>
     */
    public function addCopies(Organization $company, Organization $unit, Book $book, array $data, User $actor): Collection
    {
        $numbers = array_values(array_map(fn ($number) => $this->code((string) $number), $data['accession_nos'] ?? []));
        $barcodes = array_values($data['barcodes'] ?? []);
        $count = $numbers !== [] ? count($numbers) : (int) ($data['copies'] ?? 0);
        if ($count < 1 || $count > self::MAX_COPIES) {
            throw LibraryException::invalid('copies_count', 'copies', ['max' => self::MAX_COPIES]);
        }
        $unitId = $this->unitIn($unit, $data['unit_id'] ?? null);

        return $this->place->transaction($company, function () use ($company, $book, $numbers, $barcodes, $count, $unitId, $data, $actor) {
            $taken = $this->place->query(Copy::class, $company)->whereIn('accession_no', $numbers)->pluck('accession_no')->all();
            foreach ($numbers as $index => $number) {
                if ($number === '' || in_array($number, $taken, true) || array_search($number, $numbers, true) !== $index) {
                    throw LibraryException::invalid('accession_taken', "accession_nos.{$index}", ['number' => $number]);
                }
            }
            $codes = array_values(array_filter(array_map(fn ($code) => $code === null ? '' : $this->code((string) $code), $barcodes)));
            if ($codes !== [] && ($used = $this->place->query(Copy::class, $company)->whereIn('barcode', $codes)->value('barcode')) !== null) {
                throw LibraryException::invalid('barcode_taken', 'barcodes', ['code' => $used]);
            }
            $seq = (int) $this->place->query(Copy::class, $company)->orderByDesc('accession_seq')->lockForUpdate()->value('accession_seq');
            $copies = collect();
            for ($i = 0; $i < $count; $i++) {
                $seq++;
                $barcode = isset($barcodes[$i]) && $barcodes[$i] !== null && trim((string) $barcodes[$i]) !== '' ? $this->code((string) $barcodes[$i]) : null;
                $copy = new Copy;
                $copy->fill([
                    'organization_id' => $company->getKey(), 'book_id' => $book->getKey(), 'unit_id' => $unitId, 'accession_seq' => $seq,
                    'accession_no' => $numbers[$i] ?? str_pad((string) $seq, 6, '0', STR_PAD_LEFT), 'barcode' => $barcode, 'status' => 'available',
                    'acquired_on' => $data['acquired_on'] ?? null, 'version' => 1,
                ])->save();
                $copies->push($copy);
            }
            $this->audit->record('library.copies_added', $book, new: ['count' => $count, 'accession_nos' => $copies->pluck('accession_no')->all()], actor: $actor, organizationId: $company->getKey());

            return $copies;
        });
    }

    /**
     * @param  array<string, mixed>  $data  barcode, status (not on_loan), note, unit_id
     */
    public function updateCopy(Organization $company, Organization $unit, Copy $copy, array $data, User $actor): Copy
    {
        return $this->place->transaction($company, function () use ($company, $unit, $copy, $data, $actor) {
            $copy = $this->locked(Copy::class, $company, $copy->getKey(), (int) ($data['base_version'] ?? 0));
            $old = $copy->only(['barcode', 'status', 'unit_id']);
            if (isset($data['status']) && $data['status'] !== $copy->status && $copy->status === 'on_loan') {
                throw LibraryException::invalid('copy_on_loan', 'status');
            }
            if (array_key_exists('barcode', $data)) {
                $barcode = $data['barcode'] === null || trim((string) $data['barcode']) === '' ? null : $this->code((string) $data['barcode']);
                if ($barcode !== null && $this->place->query(Copy::class, $company)->where('barcode', $barcode)->whereKeyNot($copy->getKey())->exists()) {
                    throw LibraryException::invalid('barcode_taken', 'barcode', ['code' => $barcode]);
                }
                $copy->barcode = $barcode;
            }
            if (array_key_exists('unit_id', $data)) {
                $copy->unit_id = $this->unitIn($unit, $data['unit_id']);
            }
            $copy->fill(array_intersect_key($data, array_flip(['status', 'note', 'acquired_on'])));
            $copy->forceFill(['version' => $copy->version + 1])->save();
            $this->audit->record('library.copy_updated', $copy, old: $old, new: $copy->only(['barcode', 'status', 'unit_id']), actor: $actor, organizationId: $company->getKey());

            return $copy;
        });
    }

    public function removeCopy(Organization $company, Copy $copy, int $baseVersion, User $actor): void
    {
        $this->place->transaction($company, function () use ($company, $copy, $baseVersion, $actor) {
            $copy = $this->locked(Copy::class, $company, $copy->getKey(), $baseVersion);
            if ($this->place->query(Loan::class, $company)->where('copy_id', $copy->getKey())->exists()) {
                throw LibraryException::inUse('copy');
            }
            $copy->delete();
            $this->audit->record('library.copy_removed', $copy, old: $copy->only(['accession_no', 'barcode']), actor: $actor, organizationId: $company->getKey());
        });
    }

    /** A copy by its accession number or barcode, at the unit or below it. */
    public function copyByCode(Organization $company, Organization $unit, string $code): ?Copy
    {
        $code = $this->code($code);
        if ($code === '') {
            return null;
        }

        return $this->place->query(Copy::class, $company)->whereIn('unit_id', $this->place->subtreeIds($unit))
            ->where(fn ($query) => $query->where('accession_no', $code)->orWhere('barcode', $code))->first();
    }

    public function setCover(Organization $company, Organization $unit, Book $book, UploadedFile $upload, User $actor): Book
    {
        [$path, $mime] = $this->storeImage($company, $unit, $upload, 'covers');

        return $this->place->transaction($company, function () use ($company, $book, $path, $mime, $actor) {
            $book = $this->locked(Book::class, $company, $book->getKey(), null);
            $old = $book->cover_path;
            $book->forceFill(['cover_path' => $path, 'cover_mime' => $mime, 'version' => $book->version + 1])->save();
            if ($old !== null) {
                Storage::disk('local')->delete($old);
            }
            $this->audit->record('library.cover_set', $book, actor: $actor, organizationId: $company->getKey());

            return $book;
        });
    }

    public function removeCover(Organization $company, Book $book, User $actor): Book
    {
        if ($book->cover_path !== null) {
            Storage::disk('local')->delete($book->cover_path);
            $book->forceFill(['cover_path' => null, 'cover_mime' => null, 'version' => $book->version + 1])->save();
            $this->audit->record('library.cover_removed', $book, actor: $actor, organizationId: $company->getKey());
        }

        return $book;
    }

    /**
     * An image checked by its content (not its name) and size (rule library.image_max_kb), kept privately.
     *
     * @return array{0: string, 1: string} Path and type.
     */
    public function storeImage(Organization $company, Organization $unit, UploadedFile $upload, string $folder): array
    {
        $maxKb = (int) $this->rules->get('library.image_max_kb', $this->contexts->forOrganization($unit));
        if ($upload->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['image' => __('library::library.validation.image_size', ['max' => $maxKb])]);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (! isset(self::IMAGE_TYPES[$mime])) {
            throw LibraryException::invalid('bad_image', 'image');
        }

        return [(string) $upload->storeAs("library/{$company->getKey()}/{$folder}", Str::ulid().'.'.self::IMAGE_TYPES[$mime], 'local'), $mime];
    }

    /** A short-lived signed link to a book's or e-book's cover (null without one). */
    public function coverUrl(string $kind, string $organizationId, string $id, ?string $path): ?string
    {
        return $path === null ? null : URL::temporarySignedRoute('library.files.show', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $organizationId, 'kind' => $kind, 'id' => $id,
        ], absolute: false);
    }

    /** @param  list<?string>  $parts */
    public static function searchText(array $parts): string
    {
        return mb_substr(mb_strtolower(implode(' ', array_filter(array_map(fn ($part) => trim((string) $part), $parts)))), 0, 700);
    }

    /** A LIKE pattern for a typed search term, its wildcards taken literally. */
    public static function like(string $term): string
    {
        return '%'.addcslashes(mb_strtolower(trim($term)), '%_\\').'%';
    }

    /** A code as scanned or typed: Bangla digits read as 0-9, spaces trimmed, letters upper case. */
    public function code(string $code): string
    {
        return mb_strtoupper(trim(Digits::latin($code)));
    }

    /** The unit asked for when it is the request's unit or below it; else the request's unit. */
    public function unitIn(Organization $unit, ?string $unitId): string
    {
        if ($unitId === null || $unitId === $unit->getKey()) {
            return (string) $unit->getKey();
        }
        if (! in_array($unitId, $this->place->subtreeIds($unit), true)) {
            throw LibraryException::invalid('unit_not_here', 'unit_id');
        }

        return $unitId;
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    public function locked(string $model, Organization $company, string $id, ?int $baseVersion): mixed
    {
        $found = $this->place->query($model, $company)->whereKey($id)->lockForUpdate()->first() ?? throw LibraryException::notFound(Str::snake(class_basename($model)));
        if ($baseVersion !== null && $found->version !== $baseVersion) {
            throw LibraryException::versionConflict(['version' => $found->version]);
        }

        return $found;
    }
}
