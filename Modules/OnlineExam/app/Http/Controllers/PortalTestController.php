<?php

namespace Modules\OnlineExam\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Education\Directory\PortalStudents;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Http\OnlineExamPresenter;
use Modules\OnlineExam\Http\Requests\AnswerRequest;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Models\Instruction;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Models\TestSection;
use Modules\OnlineExam\Services\Attempts;
use Modules\OnlineExam\Services\Place;
use Modules\OnlineExam\Services\Tests;

/**
 * Online tests in the client's portal (B2B2C). The student (their "self"
 * link) takes tests of their section; a guardian (with ?record= the link
 * id) sees the child's tests and, by rule online_exam.results_to_guardians,
 * their scores. Anything not theirs is the same 404.
 */
class PortalTestController extends Controller
{
    public function __construct(
        private PortalStudents $portal,
        private Place $place,
        private Tests $tests,
        private Attempts $attempts,
        private AcademicDirectory $academic,
        private OnlineExamPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $company = $me['company'];
        $tests = $this->place->query(OnlineTest::class, $company)->whereIn('status', ['published', 'closed'])->where('session_id', $me['enrollment']['session_id'])
            ->whereIn('id', $this->place->query(TestSection::class, $company)->where('section_id', $me['enrollment']['section_id'])->select('test_id'))
            ->orderByDesc('opens_at')->limit(200)->get();
        $this->attempts->endOverdue($company, null, $me['student']['id']);
        $tries = $this->place->query(Attempt::class, $company)->where('student_id', $me['student']['id'])->whereIn('test_id', $tests->pluck('id'))->orderBy('number')->get()->groupBy('test_id');
        $scores = $this->scoresShown($company, $me);
        $now = CarbonImmutable::now();

        return response()->json([
            'data' => $tests->map(function (OnlineTest $test) use ($company, $tries, $scores, $now) {
                $mine = $tries[$test->getKey()] ?? collect();
                $counted = $this->attempts->counted($company, $test, $mine);

                return [
                    ...array_intersect_key($this->presenter->test($company, $test), array_flip(['id', 'subject_id', 'title', 'note', 'minutes', 'opens_at', 'closes_at', 'max_attempts',
                        'pass_type', 'pass_percent', 'pass_marks_centi', 'negative_percent', 'status', 'full_marks_centi', 'is_open'])),
                    'state' => match (true) {
                        $mine->contains('status', 'in_progress') => 'in_progress',
                        $this->tests->isOpen($test) && $mine->count() < $test->max_attempts => 'open',
                        $test->status === 'published' && $now->lessThan($test->opens_at) => 'upcoming',
                        default => 'done',
                    },
                    'attempts_left' => max(0, $test->max_attempts - $mine->count()),
                    'attempts' => $mine->map(fn (Attempt $attempt) => $this->summary($attempt, $scores))->values()->all(),
                    'counted_id' => $scores ? $counted?->getKey() : null,
                ];
            })->values(),
            'meta' => [
                'may_take' => $me['relation'] === 'self',
                'scores_shown' => $scores,
                'server_now' => $now->toIso8601String(),
                'student' => ['id' => $me['student']['id'], 'name' => $me['student']['name']],
                'subjects' => (object) collect($this->academic->subjects($company, $tests->pluck('subject_id')->unique()->values()->all()))
                    ->map(fn (array $subject) => ['code' => $subject['code'], 'name' => $subject['name']])->all(),
            ],
        ]);
    }

    /** Start a try (or move the one under way to this phone): the paper, the device key and the time left. */
    public function start(Request $request, string $test): JsonResponse
    {
        $me = $this->self($request);
        $company = $me['company'];
        $found = $this->place->query(OnlineTest::class, $company)->whereKey($test)->whereIn('status', ['published', 'closed'])->first() ?? throw OnlineExamException::notFound('test');
        $started = $this->attempts->start($company, $me['student']['id'], $me['enrollment'], $found, $request->user());

        return response()->json(['data' => [
            ...$this->taking($company, $started['attempt'], $found),
            'key' => $started['key'],
        ]], $started['attempt']->wasRecentlyCreated ? 201 : 200);
    }

    /** A try: under way (the student), the paper and saved answers; ended, the result as far as it is shown. */
    public function attempt(Request $request, string $attempt): JsonResponse
    {
        $me = $this->me($request);
        $company = $me['company'];
        [$found, $test] = $this->find($company, $me, $attempt);
        if ($found->status === 'in_progress') {
            $this->attempts->endOverdue($company, $test, $found->student_id);
            $found->refresh();
        }
        if ($found->status === 'in_progress') {
            if ($me['relation'] !== 'self') {
                return response()->json(['data' => $this->summary($found, false)]);
            }

            return response()->json(['data' => $this->taking($company, $found, $test)]);
        }
        $scores = $this->scoresShown($company, $me);
        $right = $test->show_answers === 'immediately' || ($test->show_answers === 'after_close' && $this->tests->isOver($test));

        return response()->json(['data' => [
            ...$this->summary($found, $scores),
            'test' => ['id' => $test->getKey(), 'title' => $test->title, 'subject_id' => $test->subject_id],
            'answers_shown' => $scores && $right,
            'paper' => $scores ? $this->presenter->paper($company, $found, true, $right) : [],
        ]]);
    }

    public function answer(AnswerRequest $request, string $attempt): JsonResponse
    {
        $me = $this->self($request);
        [$found] = $this->find($me['company'], $me, $attempt);
        $answer = $this->attempts->answer($me['company'], $found, $request->validated());

        return response()->json(['data' => ['question_id' => $answer->question_id, 'seq' => $answer->seq, 'saved_at' => $answer->saved_at->toIso8601String()]]);
    }

    public function submit(Request $request, string $attempt): JsonResponse
    {
        $me = $this->self($request);
        [$found] = $this->find($me['company'], $me, $attempt);
        $key = $request->validate(['key' => ['required', 'string', 'size:48']])['key'];
        $done = $this->attempts->submit($me['company'], $found, $key);

        return response()->json(['data' => $this->summary($done, true), 'message' => __('online_exam::exams.submitted')]);
    }

    /**
     * @param  array<string, mixed>  $me
     * @return array{0: Attempt, 1: OnlineTest}
     */
    private function find(Organization $company, array $me, string $id): array
    {
        $found = $this->place->query(Attempt::class, $company)->whereKey($id)->where('student_id', $me['student']['id'])->first() ?? throw OnlineExamException::notFound('attempt');

        return [$found, $this->place->query(OnlineTest::class, $company)->whereKey($found->test_id)->firstOrFail()];
    }

    /** @return array<string, mixed> The paper without right answers, the time left by the server's clock. */
    private function taking(Organization $company, Attempt $attempt, OnlineTest $test): array
    {
        $instruction = $test->instruction_id === null ? null : $this->place->query(Instruction::class, $company)->whereKey($test->instruction_id)->first();

        return [
            ...$this->presenter->attempt($attempt),
            'test' => ['id' => $test->getKey(), 'title' => $test->title, 'subject_id' => $test->subject_id, 'minutes' => $test->minutes, 'negative_percent' => $test->negative_percent],
            'instruction' => $instruction === null ? null : $instruction->only(['title', 'body']),
            'server_now' => CarbonImmutable::now()->toIso8601String(),
            'seconds_left' => max(0, CarbonImmutable::now()->diffInSeconds($attempt->due_at, false)),
            'grace_seconds' => $this->attempts->grace($company, $test),
            'paper' => $this->presenter->paper($company, $attempt, false, false),
        ];
    }

    /** @return array<string, mixed> */
    private function summary(Attempt $attempt, bool $scores): array
    {
        $row = $this->presenter->attempt($attempt);
        if (! $scores) {
            $row['score_centi'] = null;
            $row['passed'] = null;
        }

        return $row;
    }

    /** @param  array<string, mixed>  $me */
    private function scoresShown(Organization $company, array $me): bool
    {
        if ($me['relation'] === 'self') {
            return true;
        }
        $unit = Organization::query()->find($me['enrollment']['unit_id']) ?? $company;

        return (bool) $this->rules->get('online_exam.results_to_guardians', $this->contexts->forOrganization($unit));
    }

    /** @return array<string, mixed> */
    private function me(Request $request): array
    {
        $record = $request->validate(['record' => ['nullable', 'string', 'size:26']])['record'] ?? null;

        return $this->portal->resolve($record) ?? throw OnlineExamException::notFound('student');
    }

    /** Only the student themselves takes a test. */
    private function self(Request $request): array
    {
        $me = $this->portal->resolve(null);
        if ($me === null) {
            throw $this->portal->resolve($request->input('record')) === null ? OnlineExamException::notFound('student') : OnlineExamException::studentOnly();
        }

        return $me;
    }
}
