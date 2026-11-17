<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Http\Controllers\Concerns\InLibrary;
use Modules\Library\Http\LibraryPresenter;
use Modules\Library\Http\Requests\BookRequest;
use Modules\Library\Http\Requests\CopiesRequest;
use Modules\Library\Http\Requests\CopyRequest;
use Modules\Library\Models\Book;
use Modules\Library\Models\Copy;
use Modules\Library\Services\Catalogue;
use Modules\Library\Services\Place;

/**
 * The catalogue: books and their copies. Reading needs library.view;
 * changing needs library.manage. Copy counts are of the unit in the
 * address and the units below it.
 */
class BookController extends Controller
{
    use FindsVisibleOrganizations, InLibrary;

    public function __construct(private Place $place, private Catalogue $catalogue, private LibraryPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'active' => ['nullable', 'boolean'], 'subject' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $term = trim((string) ($filters['q'] ?? ''));
        $page = $this->place->query(Book::class, $company)
            ->when(isset($filters['active']), fn ($query) => $query->where('is_active', (bool) $filters['active']))
            ->when($filters['subject'] ?? null, fn ($query, $subject) => $query->where('subject', $subject))
            ->when($term !== '', fn ($query) => $query->where(fn ($match) => $match->where('search_text', 'like', Catalogue::like($term))
                ->orWhereIn('id', $this->place->query(Copy::class, $company)->where('accession_no', $this->catalogue->code($term))->orWhere('barcode', $this->catalogue->code($term))->select('book_id'))))
            ->orderBy('created_at', 'desc')->orderBy('id')
            ->paginate(PerPage::from($request, 30));
        $counts = $this->counts($company, $unit, $page->getCollection()->modelKeys());

        return response()->json([
            'data' => $page->getCollection()->map(fn (Book $book) => $this->presenter->book($book, $counts[$book->getKey()] ?? ['total' => 0, 'available' => 0, 'on_loan' => 0]))->values(),
            'meta' => $this->meta($page),
        ]);
    }

    public function show(string $organization, string $book): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $found = $this->record(Book::class, $company, $book);
        $copies = $this->place->query(Copy::class, $company)->where('book_id', $found->getKey())->whereIn('unit_id', $this->place->subtreeIds($unit))->orderBy('accession_seq')->get();

        return response()->json(['data' => [
            ...$this->presenter->book($found, $this->counts($company, $unit, [$found->getKey()])[$found->getKey()] ?? ['total' => 0, 'available' => 0, 'on_loan' => 0]),
            'copy_list' => $copies->map(fn (Copy $copy) => $this->presenter->copy($copy))->values(),
        ]]);
    }

    public function store(BookRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $book = $this->catalogue->saveBook($company, $unit, null, $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->book($book, $this->counts($company, $unit, [$book->getKey()])[$book->getKey()] ?? null)], 201);
    }

    public function update(BookRequest $request, string $organization, string $book): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $saved = $this->catalogue->saveBook($company, $unit, $this->record(Book::class, $company, $book), $request->validated(), $request->user());

        return response()->json(['data' => $this->presenter->book($saved, $this->counts($company, $unit, [$saved->getKey()])[$saved->getKey()] ?? null)]);
    }

    public function destroy(Request $request, string $organization, string $book): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->catalogue->removeBook($company, $this->record(Book::class, $company, $book), (int) $data['base_version'], $request->user());

        return response()->json(['data' => null, 'message' => __('library::library.book_removed')]);
    }

    public function addCopies(CopiesRequest $request, string $organization, string $book): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $copies = $this->catalogue->addCopies($company, $unit, $this->record(Book::class, $company, $book), $request->validated(), $request->user());

        return response()->json(['data' => $copies->map(fn (Copy $copy) => $this->presenter->copy($copy))->values()], 201);
    }

    public function updateCopy(CopyRequest $request, string $organization, string $copy): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $found = $this->copyHere($company, $unit, $copy);

        return response()->json(['data' => $this->presenter->copy($this->catalogue->updateCopy($company, $unit, $found, $request->validated(), $request->user()))]);
    }

    public function destroyCopy(Request $request, string $organization, string $copy): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->catalogue->removeCopy($company, $this->copyHere($company, $unit, $copy), (int) $data['base_version'], $request->user());

        return response()->json(['data' => null, 'message' => __('library::library.copy_removed')]);
    }

    public function setCover(Request $request, string $organization, string $book): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validate(['image' => ['required', 'file']]);
        $saved = $this->catalogue->setCover($company, $unit, $this->record(Book::class, $company, $book), $data['image'], $request->user());

        return response()->json(['data' => $this->presenter->book($saved)]);
    }

    public function removeCover(Request $request, string $organization, string $book): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);

        return response()->json(['data' => $this->presenter->book($this->catalogue->removeCover($company, $this->record(Book::class, $company, $book), $request->user()))]);
    }

    private function copyHere(Organization $company, Organization $unit, string $id): Copy
    {
        $copy = $this->record(Copy::class, $company, $id);
        if (! in_array($copy->unit_id, $this->place->subtreeIds($unit), true)) {
            throw LibraryException::notFound('copy');
        }

        return $copy;
    }

    /**
     * @param  list<string>  $bookIds
     * @return array<string, array{total: int, available: int, on_loan: int}>
     */
    private function counts(Organization $company, Organization $unit, array $bookIds): array
    {
        if ($bookIds === []) {
            return [];
        }
        $rows = $this->place->query(Copy::class, $company)->whereIn('book_id', $bookIds)->whereIn('unit_id', $this->place->subtreeIds($unit))
            ->selectRaw('book_id, status, count(*) as total')->groupBy('book_id', 'status')->get();
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->book_id] ??= ['total' => 0, 'available' => 0, 'on_loan' => 0];
            $counts[$row->book_id]['total'] += (int) $row->total;
            if (in_array($row->status, ['available', 'on_loan'], true)) {
                $counts[$row->book_id][$row->status] += (int) $row->total;
            }
        }

        return $counts;
    }
}
