<?php

namespace Modules\Library\Http;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Library\Models\Book;
use Modules\Library\Models\Copy;
use Modules\Library\Models\Ebook;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;
use Modules\Library\Services\Catalogue;
use Modules\Library\Services\People;
use Modules\Library\Services\Place;

/**
 * The library's records as the screens read them. Members show their name
 * from the module that keeps the person; an "other" member's phone and
 * mail only to staff (never in a portal answer).
 */
class LibraryPresenter
{
    public function __construct(private Place $place, private People $people, private Catalogue $catalogue) {}

    /** @param  array{total: int, available: int, on_loan: int}|null  $counts */
    public function book(Book $book, ?array $counts = null): array
    {
        return [
            'id' => $book->getKey(),
            'title' => (object) $book->texts('title'),
            ...$book->only(['authors', 'isbn', 'publisher', 'edition', 'language', 'subject', 'shelf', 'price_minor', 'currency', 'is_active', 'version']),
            'cover_url' => $this->catalogue->coverUrl('book', $book->organization_id, $book->getKey(), $book->cover_path),
            'copies' => $counts,
        ];
    }

    public function copy(Copy $copy): array
    {
        return [
            ...$copy->only(['id', 'book_id', 'unit_id', 'accession_no', 'barcode', 'status', 'note', 'version']),
            'acquired_on' => $copy->acquired_on?->toDateString(),
        ];
    }

    /**
     * @param  Collection<int, Member>  $members
     * @param  array<string, int>  $openLoans  By member id.
     * @return list<array<string, mixed>>
     */
    public function members(Organization $company, Collection $members, array $openLoans = [], bool $contacts = true): array
    {
        $described = $this->people->describe($company, $members);

        return $members->map(fn (Member $member) => [
            'id' => $member->getKey(), 'type' => $member->type, 'person_id' => $member->person_id, 'card_no' => $member->card_no,
            ...$described[$member->getKey()],
            'phone' => $contacts && $member->type === 'other' ? $member->phone : null,
            'email' => $contacts && $member->type === 'other' ? $member->email : null,
            'is_active' => $member->is_active, 'expires_on' => $member->expires_on?->toDateString(),
            'open_loans' => $openLoans[$member->getKey()] ?? 0, 'version' => $member->version,
        ])->values()->all();
    }

    /**
     * @param  Collection<int, Loan>  $loans
     * @return list<array<string, mixed>>
     */
    public function loans(Organization $company, Collection $loans, bool $withMembers = true): array
    {
        $books = $this->place->query(Book::class, $company)->whereKey($loans->pluck('book_id')->unique()->values())->get()->keyBy('id');
        $copies = $this->place->query(Copy::class, $company)->whereKey($loans->pluck('copy_id')->unique()->values())->get(['id', 'accession_no', 'barcode'])->keyBy('id');
        $members = $withMembers ? collect($this->members($company, $this->place->query(Member::class, $company)->whereKey($loans->pluck('member_id')->unique()->values())->get(), [], false))->keyBy('id') : collect();
        $today = $this->place->localNow($company)->toDateString();

        return $loans->map(function (Loan $loan) use ($books, $copies, $members, $today) {
            $until = $loan->returned_on?->toDateString() ?? $today;
            $book = $books[$loan->book_id] ?? null;

            return [
                'id' => $loan->getKey(), 'status' => $loan->status,
                'issued_on' => $loan->issued_on->toDateString(), 'due_on' => $loan->due_on->toDateString(), 'returned_on' => $loan->returned_on?->toDateString(),
                'days_late' => max(0, (int) CarbonImmutable::parse($loan->due_on->toDateString())->diffInDays(CarbonImmutable::parse($until), false)),
                'renewals' => $loan->renewals, 'return_condition' => $loan->return_condition, 'unit_id' => $loan->unit_id, 'version' => $loan->version,
                'book' => $book === null ? null : ['id' => $book->getKey(), 'title' => (object) $book->texts('title'), 'authors' => $book->authors],
                'copy' => ['id' => $loan->copy_id, 'accession_no' => $copies[$loan->copy_id]->accession_no ?? null],
                'member' => $members[$loan->member_id] ?? null,
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, Fine>  $fines
     * @return list<array<string, mixed>>
     */
    public function fines(Organization $company, Collection $fines, bool $withMembers = true): array
    {
        $loans = $this->place->query(Loan::class, $company)->whereKey($fines->pluck('loan_id')->unique()->values())->get(['id', 'book_id'])->keyBy('id');
        $books = $this->place->query(Book::class, $company)->whereKey($loans->pluck('book_id')->unique()->values())->get()->keyBy('id');
        $members = $withMembers ? collect($this->members($company, $this->place->query(Member::class, $company)->whereKey($fines->pluck('member_id')->unique()->values())->get(), [], false))->keyBy('id') : collect();

        return $fines->map(function (Fine $fine) use ($loans, $books, $members) {
            $book = $books[$loans[$fine->loan_id]->book_id ?? ''] ?? null;

            return [
                ...$fine->only(['id', 'loan_id', 'kind', 'days_late', 'amount_minor', 'currency', 'status', 'bill_number', 'method', 'reason', 'version']),
                'settled_at' => $fine->settled_at?->toIso8601String(),
                'created_at' => $fine->created_at?->toIso8601String(),
                'book' => $book === null ? null : ['id' => $book->getKey(), 'title' => (object) $book->texts('title')],
                'member' => $members[$fine->member_id] ?? null,
            ];
        })->values()->all();
    }

    public function ebook(Ebook $ebook): array
    {
        return [
            'id' => $ebook->getKey(),
            'title' => (object) $ebook->texts('title'),
            ...$ebook->only(['authors', 'edition', 'language', 'level_id', 'subject_id', 'file_mime', 'file_bytes', 'is_active', 'version']),
            'cover_url' => $this->catalogue->coverUrl('ebook_cover', $ebook->organization_id, $ebook->getKey(), $ebook->cover_path),
        ];
    }
}
