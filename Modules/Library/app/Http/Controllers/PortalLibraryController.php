<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Education\Directory\PortalStudents;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Http\Controllers\Concerns\InLibrary;
use Modules\Library\Http\LibraryPresenter;
use Modules\Library\Models\Ebook;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;
use Modules\Library\Services\Ebooks;
use Modules\Library\Services\People;
use Modules\Library\Services\Place;

/**
 * One's own library: a student (their "self" link) or a guardian (with
 * ?record= the link id) in the client's portal sees the student's loans,
 * fines and the e-books of the student's class; a staff member sees their
 * own loans at /library/my. Anything not theirs is the same 404.
 */
class PortalLibraryController extends Controller
{
    use FindsVisibleOrganizations, InLibrary;

    /** Past loans shown next to the open ones. */
    private const HISTORY = 20;

    public function __construct(
        private Place $place,
        private People $people,
        private Ebooks $ebooks,
        private LibraryPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $me = $this->student($request);
        $company = $me['company'];
        $member = $this->place->query(Member::class, $company)->where('type', 'student')->where('person_id', $me['student']['id'])->first();
        $ebooks = $this->ebooks->forLevel($company, $me['enrollment']['level_id'])->orderByDesc('created_at')->limit(200)->get();

        return response()->json(['data' => [
            'student' => ['name' => $me['student']['name'], 'code' => $me['student']['code']],
            ...$this->own($company, $member),
            'ebooks' => $ebooks->map(fn (Ebook $ebook) => $this->presenter->ebook($ebook))->values(),
        ]]);
    }

    public function ebookLink(Request $request, string $ebook): JsonResponse
    {
        $me = $this->student($request);
        $found = $this->ebooks->forLevel($me['company'], $me['enrollment']['level_id'])->whereKey($ebook)->first() ?? throw LibraryException::notFound('ebook');

        return response()->json(['data' => ['url' => $this->ebooks->fileUrl($found)]]);
    }

    /** A staff member's own loans and fines (any login that is a member here). */
    public function mine(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $member = $this->people->memberForUser($company, $request->user(), $this->place);

        return response()->json(['data' => $this->own($company, $member)]);
    }

    /** @return array<string, mixed> */
    private function own(Organization $company, ?Member $member): array
    {
        if ($member === null) {
            return ['member' => null, 'loans' => [], 'fines' => []];
        }
        $open = $this->place->query(Loan::class, $company)->where('member_id', $member->getKey())->where('status', 'open')->orderBy('due_on')->get();
        $past = $this->place->query(Loan::class, $company)->where('member_id', $member->getKey())->where('status', '!=', 'open')->orderByDesc('returned_on')->limit(self::HISTORY)->get();
        $fines = $this->place->query(Fine::class, $company)->where('member_id', $member->getKey())->whereIn('status', ['due', 'billed'])->orderByDesc('created_at')->get();

        return [
            'member' => ['card_no' => $member->card_no, 'is_active' => $member->is_active, 'expires_on' => $member->expires_on?->toDateString()],
            'loans' => $this->presenter->loans($company, $open->concat($past), false),
            'fines' => array_map(fn (array $fine) => collect($fine)->except(['reason', 'member'])->all(), $this->presenter->fines($company, $fines, false)),
        ];
    }

    /** @return array{company: Organization, student: array<string, mixed>, enrollment: array<string, mixed>, relation: string} */
    private function student(Request $request): array
    {
        $record = $request->validate(['record' => ['nullable', 'string', 'size:26']])['record'] ?? null;

        return app(PortalStudents::class)->resolve($record) ?? throw LibraryException::notFound('student');
    }
}
