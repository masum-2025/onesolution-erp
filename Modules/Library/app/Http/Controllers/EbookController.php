<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Library\Http\Controllers\Concerns\InLibrary;
use Modules\Library\Http\LibraryPresenter;
use Modules\Library\Http\Requests\EbookRequest;
use Modules\Library\Models\Ebook;
use Modules\Library\Services\Catalogue;
use Modules\Library\Services\Ebooks;
use Modules\Library\Services\Place;

/**
 * E-books: staff read the list and open files with library.view; adding,
 * changing and removing needs library.manage. A file opens through a
 * short-lived signed link asked for here.
 */
class EbookController extends Controller
{
    use FindsVisibleOrganizations, InLibrary;

    public function __construct(private Place $place, private Ebooks $ebooks, private LibraryPresenter $presenter) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'level_id' => ['nullable', 'string', 'size:26'], 'subject_id' => ['nullable', 'string', 'size:26'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->place->query(Ebook::class, $company)
            ->when($filters['level_id'] ?? null, fn ($query, $id) => $query->where('level_id', $id))
            ->when($filters['subject_id'] ?? null, fn ($query, $id) => $query->where('subject_id', $id))
            ->when(trim((string) ($filters['q'] ?? '')) !== '', fn ($query) => $query->where('search_text', 'like', Catalogue::like((string) $filters['q'])))
            ->orderByDesc('created_at')->orderBy('id')
            ->paginate(PerPage::from($request, 30));

        return response()->json(['data' => $page->getCollection()->map(fn (Ebook $ebook) => $this->presenter->ebook($ebook))->values(), 'meta' => $this->meta($page)]);
    }

    public function store(EbookRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validated();
        $ebook = $this->ebooks->save($company, $unit, null, $data, $request->file('file'), $request->user());

        return response()->json(['data' => $this->presenter->ebook($ebook)], 201);
    }

    public function update(EbookRequest $request, string $organization, string $ebook): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $saved = $this->ebooks->save($company, $unit, $this->record(Ebook::class, $company, $ebook), $request->validated(), $request->file('file'), $request->user());

        return response()->json(['data' => $this->presenter->ebook($saved)]);
    }

    public function destroy(Request $request, string $organization, string $ebook): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->ebooks->remove($company, $this->record(Ebook::class, $company, $ebook), (int) $data['base_version'], $request->user());

        return response()->json(['data' => null, 'message' => __('library::library.ebook_removed')]);
    }

    public function setCover(Request $request, string $organization, string $ebook): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.manage', $unit);
        $data = $request->validate(['image' => ['required', 'file']]);

        return response()->json(['data' => $this->presenter->ebook($this->ebooks->setCover($company, $unit, $this->record(Ebook::class, $company, $ebook), $data['image'], $request->user()))]);
    }

    public function link(string $organization, string $ebook): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.view', $unit);

        return response()->json(['data' => ['url' => $this->ebooks->fileUrl($this->record(Ebook::class, $company, $ebook))]]);
    }
}
