<?php

namespace Modules\Notices\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Notices\Services\Board;
use Modules\Notices\Services\Place;

/**
 * The signed-in person's own notice board in their current organization:
 * staff and portal members (students, guardians) alike. Only their own
 * rows; anyone else's is the same 404.
 */
class BoardController extends Controller
{
    public function __construct(private CurrentContext $context, private Place $place, private Board $board) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1']]);
        $company = $this->place->companyOf($this->context->organization());
        $page = $this->board->inbox($company, $request->user())->paginate(PerPage::from($request, 30));

        return response()->json([
            'data' => $this->board->present($company, $page->getCollection(), app()->getLocale()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'unread' => $this->board->unread($company, $request->user())],
        ]);
    }

    public function unread(Request $request): JsonResponse
    {
        $company = $this->place->companyOf($this->context->organization());

        return response()->json(['data' => ['unread' => $this->board->unread($company, $request->user())]]);
    }

    /** Opening a notice marks it read. */
    public function read(Request $request, string $recipient): JsonResponse
    {
        $company = $this->place->companyOf($this->context->organization());

        return response()->json(['data' => $this->board->open($company, $request->user(), $recipient, app()->getLocale())]);
    }

    /** "I have read and understood" on a notice that asks for it. */
    public function acknowledge(Request $request, string $recipient): JsonResponse
    {
        $company = $this->place->companyOf($this->context->organization());

        return response()->json(['data' => $this->board->open($company, $request->user(), $recipient, app()->getLocale(), acknowledge: true)]);
    }
}
