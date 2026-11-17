<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Library\Http\Controllers\Concerns\InLibrary;
use Modules\Library\Http\LibraryPresenter;
use Modules\Library\Models\Book;
use Modules\Library\Models\Copy;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;
use Modules\Library\Services\People;
use Modules\Library\Services\Place;

/**
 * What the screens need to start (setup) and the library's reports: stock
 * by state, most borrowed books in a period, and money owed by state. All
 * of the unit in the address and below it (library.view).
 */
class ReportController extends Controller
{
    use FindsVisibleOrganizations, InLibrary;

    /** Books on the "most borrowed" list. */
    private const TOP = 20;

    public function __construct(
        private Place $place,
        private People $people,
        private LibraryPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** Which modules help here, the rules in force at the unit, the currency, and (Education on) classes and subjects for e-books. */
    public function setup(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $context = $this->contexts->forOrganization($unit);
        $education = $this->people->educationOn($company);
        $academic = $education ? app(AcademicDirectory::class) : null;

        return response()->json(['data' => [
            // Which buttons to show; the server checks each step again.
            'can' => collect(['desk', 'manage', 'waive'])->mapWithKeys(fn (string $ability) => [$ability => Gate::allows("library.{$ability}", $unit)])->all(),
            'modules' => ['education' => $education, 'hrm' => $this->people->hrmOn($company), 'education_fees' => $this->people->feesOn($company)],
            'currency' => $this->place->currency($company),
            'today' => $this->place->localNow($company)->toDateString(),
            'rules' => collect(['loan_days', 'loan_days_staff', 'max_books_per_member', 'max_books_staff', 'max_renewals', 'block_when_overdue', 'fine_per_day', 'fine_cap', 'lost_book_charge', 'bill_fines_to_fees', 'image_max_kb', 'ebook_max_kb'])
                ->mapWithKeys(fn (string $key) => [$key => $this->rules->get("library.{$key}", $context)])->all(),
            'levels' => $academic?->levels($company) ?? [],
            'subjects' => $academic?->allSubjects($company) ?? [],
            'sessions' => $academic?->sessions($company) ?? [],
        ]]);
    }

    public function summary(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $filters = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $today = $this->place->localNow($company);
        $from = $filters['from'] ?? $today->subDays(30)->toDateString();
        $to = $filters['to'] ?? $today->toDateString();
        $units = $this->place->subtreeIds($unit);

        // Counted here, not in SQL (no vendor SQL; a library's rows are few enough).
        $stock = $this->place->query(Copy::class, $company)->whereIn('unit_id', $units)->pluck('status')->countBy();
        $loans = $this->place->query(Loan::class, $company)->whereIn('unit_id', $units);
        $popular = (clone $loans)->whereBetween('issued_on', [$from, $to])->pluck('book_id')->countBy()
            ->map(fn (int $total, string $bookId) => (object) ['book_id' => $bookId, 'total' => $total])
            ->sort(fn (object $a, object $b) => [$b->total, $a->book_id] <=> [$a->total, $b->book_id])->take(self::TOP)->values();
        $books = $this->place->query(Book::class, $company)->whereKey($popular->pluck('book_id'))->get()->keyBy('id');
        $fines = $this->place->query(Fine::class, $company)->whereIn('unit_id', $units)->get(['status', 'currency', 'amount_minor'])
            ->groupBy(fn ($fine) => $fine->status.'|'.$fine->currency)
            ->map(fn ($rows) => (object) ['status' => $rows->first()->status, 'currency' => $rows->first()->currency, 'amount' => $rows->sum('amount_minor'), 'total' => $rows->count()])
            ->values();

        return response()->json(['data' => [
            'from' => $from, 'to' => $to,
            'titles' => $this->place->query(Book::class, $company)->where('is_active', true)->count(),
            'members' => $this->place->query(Member::class, $company)->where('is_active', true)->count(),
            'stock' => (object) $stock->all(),
            'open_loans' => (clone $loans)->where('status', 'open')->count(),
            'overdue' => (clone $loans)->where('status', 'open')->where('due_on', '<', $today->toDateString())->count(),
            'issued_in_period' => (clone $loans)->whereBetween('issued_on', [$from, $to])->count(),
            'popular' => $popular->map(fn ($row) => [
                'book' => isset($books[$row->book_id]) ? ['id' => $row->book_id, 'title' => (object) $books[$row->book_id]->texts('title'), 'authors' => $books[$row->book_id]->authors] : null,
                'loans' => (int) $row->total,
            ])->values(),
            'fines' => $fines->map(fn ($row) => ['status' => $row->status, 'currency' => $row->currency, 'amount_minor' => (int) $row->amount, 'count' => (int) $row->total])->values(),
        ]]);
    }
}
