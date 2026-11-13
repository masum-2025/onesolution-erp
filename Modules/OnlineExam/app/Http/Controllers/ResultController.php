<?php

namespace Modules\OnlineExam\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Directory\AcademicDirectory;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Http\Controllers\Concerns\InOnlineExam;
use Modules\OnlineExam\Http\OnlineExamPresenter;
use Modules\OnlineExam\Http\Requests\MarkAnswersRequest;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Services\Attempts;
use Modules\OnlineExam\Services\ExamLink;
use Modules\OnlineExam\Services\Place;
use Modules\OnlineExam\Services\Tests;

/**
 * A test's results for staff: who may change the test (its teacher, or
 * who manages) or holds online_exam.mark at the unit reads every try with
 * its answers, marks short answers, and sends the marks to an exam paper
 * (that last one needs online_exam.mark).
 */
class ResultController extends Controller
{
    use FindsVisibleOrganizations, InOnlineExam;

    public function __construct(
        private Place $place,
        private Tests $tests,
        private Attempts $attempts,
        private ExamLink $examLink,
        private AcademicDirectory $academic,
        private OnlineExamPresenter $presenter,
    ) {}

    /** Every student of the test's sections with their tries and the try that counts. */
    public function index(Request $request, string $organization, string $test): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->test($company, $unit, $request, $test);
        $this->attempts->endOverdue($company, $found);
        $tries = $this->place->query(Attempt::class, $company)->where('test_id', $found->getKey())->orderBy('number')->get()->groupBy('student_id');
        $rows = [];
        foreach ($this->tests->sectionIds($company, $found) as $sectionId) {
            $students = $this->academic->sectionStudents($company, $sectionId);
            $rolls = $this->academic->rollNumbers($company, $found->session_id, array_column($students, 'id'));
            foreach ($students as $student) {
                $mine = $tries[$student['id']] ?? collect();
                $counted = $this->attempts->counted($company, $found, $mine);
                $rows[] = [
                    'student' => ['id' => $student['id'], 'code' => $student['code'], 'name' => $student['name'], 'roll' => $rolls[$student['id']] ?? null, 'section_id' => $sectionId],
                    'attempts' => $mine->map(fn (Attempt $attempt) => $this->presenter->attempt($attempt))->values()->all(),
                    'counted_id' => $counted?->getKey(),
                ];
            }
        }
        $all = $tries->flatten();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'test' => $this->presenter->test($company, $found),
                'counts' => [
                    'students' => count($rows),
                    'started' => $tries->count(),
                    'in_progress' => $all->where('status', 'in_progress')->count(),
                    'to_mark' => $all->where('status', 'marking')->count(),
                    'passed' => collect($rows)->filter(fn ($row) => $row['counted_id'] !== null && $all->firstWhere('id', $row['counted_id'])?->passed)->count(),
                ],
                ...$this->names($company, collect([$found]), $this->tests->sectionIds($company, $found)),
            ],
        ]);
    }

    /** One try with every answer, the marks and the right answers. */
    public function show(Request $request, string $organization, string $attempt): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        [$found, $test] = $this->attempt($company, $unit, $request, $attempt);

        return $this->review($company, $found, $test);
    }

    public function mark(MarkAnswersRequest $request, string $organization, string $attempt): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        [$found, $test] = $this->attempt($company, $unit, $request, $attempt);
        $data = $request->validated();

        return $this->review($company, $this->attempts->mark($company, $found, $data['marks'], (int) $data['base_version'], $request->user()), $test);
    }

    /** Parts of exam papers (this class and subject, exams in marking) the marks can go to. */
    public function parts(Request $request, string $organization, string $test): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->test($company, $unit, $request, $test);

        return response()->json(['data' => $this->examLink->parts($company, $found), 'meta' => ['available' => $this->examLink->available($company)]]);
    }

    public function send(Request $request, string $organization, string $test): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('online_exam.mark', $unit);
        $found = $this->test($company, $unit, $request, $test);
        $part = $request->validate(['part_id' => ['required', 'string', 'size:26']])['part_id'];
        $entered = $this->examLink->send($company, $found, $part, $request->user());

        return response()->json([
            'data' => $this->presenter->test($company, $found->refresh()),
            'message' => trans_choice('online_exam::exams.sent_to_paper', $entered, ['count' => $entered]),
        ]);
    }

    private function test(Organization $company, Organization $unit, Request $request, string $id): OnlineTest
    {
        Gate::authorize('online_exam.view', $unit);
        $found = $this->place->query(OnlineTest::class, $company)->whereIn('unit_id', $this->place->subtreeIds($unit))->whereKey($id)->first()
            ?? throw OnlineExamException::notFound('test');
        if (! Gate::allows('online_exam.mark', $unit) && ! $this->tests->mayChange($company, $unit, $request->user(), $found)) {
            throw OnlineExamException::notFound('test');
        }

        return $found;
    }

    /** @return array{0: Attempt, 1: OnlineTest} */
    private function attempt(Organization $company, Organization $unit, Request $request, string $id): array
    {
        $found = $this->place->query(Attempt::class, $company)->whereKey($id)->first() ?? throw OnlineExamException::notFound('attempt');
        $test = $this->test($company, $unit, $request, $found->test_id);
        if ($found->status === 'in_progress') {
            $this->attempts->endOverdue($company, $test, $found->student_id);
            $found->refresh();
        }

        return [$found, $test];
    }

    private function review(Organization $company, Attempt $attempt, OnlineTest $test): JsonResponse
    {
        $student = $this->academic->student($company, $attempt->student_id);

        return response()->json([
            'data' => [
                ...$this->presenter->attempt($attempt),
                'student' => $student === null ? null : ['id' => $student['id'], 'code' => $student['code'], 'name' => $student['name']],
                'paper' => $attempt->status === 'in_progress' ? [] : $this->presenter->paper($company, $attempt, true, true),
            ],
            'meta' => ['test' => $this->presenter->test($company, $test)],
        ]);
    }
}
