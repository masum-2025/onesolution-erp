<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Http\Controllers\Concerns\InLibrary;
use Modules\Library\Http\LibraryPresenter;
use Modules\Library\Http\Requests\IssueRequest;
use Modules\Library\Http\Requests\ReturnRequest;
use Modules\Library\Models\Book;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Services\Catalogue;
use Modules\Library\Services\Desk;
use Modules\Library\Services\Members;
use Modules\Library\Services\Place;

/**
 * The library desk (library.desk): look up a scanned code, lend, take back,
 * renew, write off as lost. The answers carry the loan and any fine made,
 * so the screen can say "3 days late: fine 15 taka on the fee bill".
 */
class DeskController extends Controller
{
    use FindsVisibleOrganizations, InLibrary;

    public function __construct(
        private Place $place,
        private Desk $desk,
        private Catalogue $catalogue,
        private Members $members,
        private LibraryPresenter $presenter,
    ) {}

    /** What a scanned code is: a copy here (with its book and open loan) or a member (with open loans and due fines). */
    public function lookup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.desk', $unit);
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:50']])['code'];
        $copy = $this->catalogue->copyByCode($company, $unit, $code);
        if ($copy !== null) {
            $book = $this->place->query(Book::class, $company)->whereKey($copy->book_id)->first();
            $loan = $this->place->query(Loan::class, $company)->where('copy_id', $copy->getKey())->where('status', 'open')->get();

            return response()->json(['data' => [
                'kind' => 'copy', 'copy' => $this->presenter->copy($copy), 'book' => $book === null ? null : $this->presenter->book($book),
                'loan' => $this->presenter->loans($company, $loan)[0] ?? null,
            ]]);
        }
        $member = $this->members->find($company, $code);
        if ($member !== null) {
            $loans = $this->place->query(Loan::class, $company)->where('member_id', $member->getKey())->where('status', 'open')->orderBy('due_on')->get();
            $fines = $this->place->query(Fine::class, $company)->where('member_id', $member->getKey())->where('status', 'due')->get();

            return response()->json(['data' => [
                'kind' => 'member', 'member' => $this->presenter->members($company, collect([$member]), [$member->getKey() => $loans->count()])[0],
                'loans' => $this->presenter->loans($company, $loans, false), 'fines' => $this->presenter->fines($company, $fines, false),
            ]]);
        }

        return response()->json(['data' => ['kind' => null], 'message' => __('library::library.errors.code_not_found', ['code' => $code])], 404);
    }

    public function issue(IssueRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.desk', $unit);
        $data = $request->validated();
        $loan = $this->desk->issue($company, $unit, $data, $request->user(), $data['op_id'] ?? null);

        return response()->json(['data' => $this->presenter->loans($company, collect([$loan]))[0], 'message' => __('library::library.issued', ['date' => $loan->due_on->toDateString()])], 201);
    }

    public function receive(ReturnRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.desk', $unit);
        $data = $request->validated();
        ['loan' => $loan, 'fines' => $fines] = $this->desk->receive($company, $unit, $data, $request->user(), $data['op_id'] ?? null);

        return response()->json(['data' => ['loan' => $this->presenter->loans($company, collect([$loan]))[0], 'fines' => $this->presenter->fines($company, collect($fines), false)]]);
    }

    public function renew(Request $request, string $organization, string $loan): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.desk', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $renewed = $this->desk->renew($company, $this->loanHere($company, $unit, $loan), (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->loans($company, collect([$renewed]))[0]]);
    }

    public function lost(Request $request, string $organization, string $loan): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('library.desk', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        ['loan' => $closed, 'fines' => $fines] = $this->desk->lost($company, $this->loanHere($company, $unit, $loan), (int) $data['base_version'], $request->user());

        return response()->json(['data' => ['loan' => $this->presenter->loans($company, collect([$closed]))[0], 'fines' => $this->presenter->fines($company, collect($fines), false)]]);
    }

    private function loanHere(Organization $company, Organization $unit, string $id): Loan
    {
        $loan = $this->record(Loan::class, $company, $id);
        if (! in_array($loan->unit_id, $this->place->subtreeIds($unit), true)) {
            throw LibraryException::notFound('loan');
        }

        return $loan;
    }
}
