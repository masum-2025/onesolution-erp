<?php

namespace Modules\OnlineExam\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\OnlineExam\Events\AttemptFinished;
use Modules\OnlineExam\Events\ResultReady;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Models\Answer;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Models\Question;
use Modules\OnlineExam\Models\QuestionOption;

/**
 * A student's tries at a test.
 *
 * - Started only by the student, while the test is open, for a test of
 *   their section, within its tries. The paper (which questions, in what
 *   order, option order, marks) is fixed at the start.
 * - The server keeps the time: due = start + minutes, never after the
 *   test closes. An answer saved after due plus the grace seconds (rule
 *   online_exam.grace_seconds) is refused and the try ends.
 * - Answers are saved one by one: a resend with the same op_id is the same
 *   save; an older save (lower seq) never overwrites a newer one; so a
 *   phone that queued answers on a weak network loses nothing.
 * - One device at a time: starting again while a try is under way moves
 *   it to the new device (a new key); the old device's saves are refused.
 * - Ended by the student or by time (the scheduler, or the next read);
 *   marked by itself, or waiting for a teacher when it has a short answer.
 */
class Attempts
{
    public function __construct(
        private Place $place,
        private Tests $tests,
        private Marking $marking,
        private Questions $questions,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * Start a try, or move the one under way to this device.
     *
     * @param  array<string, mixed>  $enrollment
     * @return array{attempt: Attempt, key: string}
     */
    public function start(Organization $company, string $studentId, array $enrollment, OnlineTest $test, User $actor): array
    {
        if (! in_array($enrollment['section_id'], $this->tests->sectionIds($company, $test), true) || $enrollment['session_id'] !== $test->session_id) {
            throw OnlineExamException::notFound('test');
        }
        $this->endOverdue($company, $test, $studentId);

        return $this->place->transaction($company, function () use ($company, $studentId, $test, $actor) {
            $test = $this->place->query(OnlineTest::class, $company)->whereKey($test->getKey())->lockForUpdate()->firstOrFail();
            $key = Str::random(48);
            $running = $this->place->query(Attempt::class, $company)->where('test_id', $test->getKey())->where('student_id', $studentId)->where('status', 'in_progress')->first();
            if ($running !== null) {
                $running->forceFill(['session_hash' => hash('sha256', $key)])->save();

                return ['attempt' => $running, 'key' => $key];
            }
            if (! $this->tests->isOpen($test)) {
                throw OnlineExamException::notOpen();
            }
            $tries = $this->place->query(Attempt::class, $company)->where('test_id', $test->getKey())->where('student_id', $studentId)->count();
            if ($tries >= $test->max_attempts) {
                throw OnlineExamException::noAttemptsLeft($test->max_attempts);
            }
            $paper = $this->paper($company, $test);
            $now = CarbonImmutable::now();
            $attempt = new Attempt([
                'organization_id' => $company->getKey(), 'test_id' => $test->getKey(), 'student_id' => $studentId, 'number' => $tries + 1,
                'started_by' => $actor->getKey(), 'started_at' => $now, 'due_at' => min($now->addMinutes($test->minutes), $test->closes_at),
                'full_centi' => array_sum(array_column($paper, 'm')), 'paper' => $paper, 'session_hash' => hash('sha256', $key),
            ]);
            $attempt->save();

            return ['attempt' => $attempt, 'key' => $key];
        });
    }

    /**
     * Save one answer: {question_id, option_ids?, text?, seq, op_id, key}.
     *
     * @param  array<string, mixed>  $data
     */
    public function answer(Organization $company, Attempt $attempt, array $data): Answer
    {
        $done = $this->place->query(Answer::class, $company)->where('op_id', $data['op_id'])->first();
        if ($done !== null) {
            if ($done->attempt_id !== $attempt->getKey()) {
                throw OnlineExamException::notFound('attempt');
            }

            return $done;
        }
        $result = $this->place->transaction($company, function () use ($company, $attempt, $data) {
            $attempt = $this->locked($company, $attempt);
            if ($attempt->status !== 'in_progress') {
                throw OnlineExamException::timeOver();
            }
            $this->checkKey($attempt, (string) $data['key']);
            if ($this->pastGrace($company, $attempt)) {
                return null;
            }
            $item = collect($attempt->paper)->firstWhere('q', $data['question_id']) ?? throw OnlineExamException::notFound('question');
            $question = $this->place->query(Question::class, $company)->whereKey($item['q'])->firstOrFail();
            $value = $this->value($question, $item, $data);
            $answer = $this->place->query(Answer::class, $company)->where('attempt_id', $attempt->getKey())->where('question_id', $question->getKey())->first();
            if ($answer !== null && $answer->seq > (int) $data['seq']) {
                return $answer;
            }
            ($answer ??= new Answer(['organization_id' => $company->getKey(), 'attempt_id' => $attempt->getKey(), 'question_id' => $question->getKey()]))
                ->fill([...$value, 'seq' => (int) $data['seq'], 'op_id' => $data['op_id'], 'saved_at' => CarbonImmutable::now()])->save();

            return $answer;
        });
        if ($result === null) {
            $this->finish($company, $attempt->refresh(), 'time');
            throw OnlineExamException::timeOver();
        }

        return $result;
    }

    /** The student ends the try (a repeat answers with the ended try). */
    public function submit(Organization $company, Attempt $attempt, string $key): Attempt
    {
        if ($attempt->status !== 'in_progress') {
            return $attempt;
        }
        $this->checkKey($attempt, $key);

        return $this->finish($company, $attempt, $this->pastGrace($company, $attempt) ? 'time' : 'student');
    }

    /** End and mark a try (by the student or by time); a short answer leaves it waiting for a teacher. */
    public function finish(Organization $company, Attempt $attempt, string $by): Attempt
    {
        $finished = $this->place->transaction($company, function () use ($company, $attempt, $by) {
            $attempt = $this->locked($company, $attempt);
            if ($attempt->status !== 'in_progress') {
                return null;
            }
            $test = $this->place->query(OnlineTest::class, $company)->whereKey($attempt->test_id)->firstOrFail();
            [$questions, $options, $answers] = $this->parts($company, $attempt);
            $waiting = false;
            foreach ($attempt->paper as $item) {
                $question = $questions[$item['q']] ?? null;
                if ($question === null) {
                    continue;
                }
                $answer = $answers[$item['q']] ?? null;
                $result = $this->marking->mark($question, $options[$item['q']] ?? [], $answer, (int) $item['m'], (int) $test->negative_percent);
                $waiting = $waiting || $result['marks'] === null;
                if ($answer !== null) {
                    $answer->forceFill(['marks_centi' => $result['marks'], 'is_correct' => $result['correct']])->save();
                }
            }
            $attempt->forceFill(['finished_at' => min(CarbonImmutable::now(), $attempt->due_at), 'finished_by' => $by, 'version' => $attempt->version + 1])->save();
            $this->total($company, $attempt, $test, $waiting);

            return $attempt;
        });
        if ($finished === null) {
            return $attempt->refresh();
        }
        AttemptFinished::dispatch($company->getKey(), $finished->getKey());
        if ($finished->status === 'marked') {
            ResultReady::dispatch($company->getKey(), $finished->getKey());
        }

        return $finished;
    }

    /**
     * A teacher marks short answers: [{question_id, marks_centi}] (0 up to the question's marks).
     *
     * @param  list<array{question_id: string, marks_centi: int}>  $rows
     */
    public function mark(Organization $company, Attempt $attempt, array $rows, int $baseVersion, User $actor): Attempt
    {
        $wasMarked = $attempt->status === 'marked';
        $marked = $this->place->transaction($company, function () use ($company, $attempt, $rows, $baseVersion, $actor) {
            $attempt = $this->locked($company, $attempt);
            if ($attempt->version !== $baseVersion) {
                throw OnlineExamException::versionConflict(['version' => $attempt->version]);
            }
            if ($attempt->status === 'in_progress') {
                throw OnlineExamException::wrongStatus($attempt->status);
            }
            $test = $this->place->query(OnlineTest::class, $company)->whereKey($attempt->test_id)->firstOrFail();
            [$questions, , $answers] = $this->parts($company, $attempt);
            $paper = collect($attempt->paper)->keyBy('q');
            $changes = [];
            foreach ($rows as $row) {
                $question = $questions[$row['question_id']] ?? null;
                if ($question === null || $question->type !== 'short' || ! isset($paper[$row['question_id']])) {
                    throw OnlineExamException::notFound('question');
                }
                $max = (int) $paper[$row['question_id']]['m'];
                if ($row['marks_centi'] > $max) {
                    throw OnlineExamException::marksTooHigh(number_format($max / 100, 2));
                }
                $answer = $answers[$row['question_id']] ?? null;
                if ($answer === null) {
                    continue;
                }
                $changes[$row['question_id']] = ['old' => $answer->marks_centi, 'new' => (int) $row['marks_centi']];
                $answer->forceFill(['marks_centi' => (int) $row['marks_centi'], 'is_correct' => $row['marks_centi'] > 0, 'marked_by' => $actor->getKey()])->save();
            }
            $waiting = $this->place->query(Answer::class, $company)->where('attempt_id', $attempt->getKey())->whereNull('marks_centi')->exists();
            $attempt->forceFill(['marked_by' => $actor->getKey(), 'marked_at' => CarbonImmutable::now(), 'version' => $attempt->version + 1])->save();
            $this->total($company, $attempt, $test, $waiting);
            $this->audit->record('online_exam.answers_marked', $attempt, old: array_map(fn ($change) => $change['old'], $changes), new: [
                ...array_map(fn ($change) => $change['new'], $changes), 'score_centi' => $attempt->score_centi, 'status' => $attempt->status,
            ], actor: $actor, organizationId: $company->getKey());

            return $attempt;
        });
        if (! $wasMarked && $marked->status === 'marked') {
            ResultReady::dispatch($company->getKey(), $marked->getKey());
        }

        return $marked;
    }

    /** Ends tries past their time (a test's, one student's, or every one of the institution). */
    public function endOverdue(Organization $company, ?OnlineTest $test = null, ?string $studentId = null): int
    {
        $grace = $test === null ? 0 : $this->grace($company, $test);
        $overdue = $this->place->query(Attempt::class, $company)->where('status', 'in_progress')
            ->where('due_at', '<', CarbonImmutable::now()->subSeconds($grace))
            ->when($test !== null, fn ($query) => $query->where('test_id', $test->getKey()))
            ->when($studentId !== null, fn ($query) => $query->where('student_id', $studentId))
            ->get();
        $ended = 0;
        foreach ($overdue as $attempt) {
            if ($test !== null || $this->pastGrace($company, $attempt)) {
                $this->finish($company, $attempt, 'time');
                $ended++;
            }
        }

        return $ended;
    }

    /**
     * The try that is the student's result by the rule online_exam.attempt_counts (best, last, first), among marked tries.
     *
     * @param  Collection<int, Attempt>  $tries
     */
    public function counted(Organization $company, OnlineTest $test, Collection $tries): ?Attempt
    {
        $marked = $tries->where('status', 'marked');
        $unit = Organization::query()->find($test->unit_id) ?? $company;

        return match ((string) $this->rules->get('online_exam.attempt_counts', $this->contexts->forOrganization($unit))) {
            'last' => $marked->sortByDesc('number')->first(),
            'first' => $marked->sortBy('number')->first(),
            default => $marked->sortBy([['score_centi', 'desc'], ['number', 'asc']])->first(),
        };
    }

    /**
     * @return array{0: Collection<string, Question>, 1: array<string, Collection<int, QuestionOption>>, 2: Collection<string, Answer>}
     */
    public function parts(Organization $company, Attempt $attempt): array
    {
        $ids = array_column($attempt->paper, 'q');

        return [
            $this->place->query(Question::class, $company)->whereKey($ids)->get()->keyBy('id'),
            $this->place->query(QuestionOption::class, $company)->whereIn('question_id', $ids)->orderBy('sort_order')->get()->groupBy('question_id')->all(),
            $this->place->query(Answer::class, $company)->where('attempt_id', $attempt->getKey())->get()->keyBy('question_id'),
        ];
    }

    public function grace(Organization $company, OnlineTest $test): int
    {
        $unit = Organization::query()->find($test->unit_id) ?? $company;

        return (int) $this->rules->get('online_exam.grace_seconds', $this->contexts->forOrganization($unit));
    }

    private function pastGrace(Organization $company, Attempt $attempt): bool
    {
        $test = $this->place->query(OnlineTest::class, $company)->whereKey($attempt->test_id)->firstOrFail();

        return CarbonImmutable::now()->greaterThan($attempt->due_at->addSeconds($this->grace($company, $test)));
    }

    private function total(Organization $company, Attempt $attempt, OnlineTest $test, bool $waiting): void
    {
        if ($waiting) {
            $attempt->forceFill(['status' => 'marking', 'score_centi' => null, 'passed' => null])->save();

            return;
        }
        $score = max(0, (int) $this->place->query(Answer::class, $company)->where('attempt_id', $attempt->getKey())->sum('marks_centi'));
        $attempt->forceFill(['status' => 'marked', 'score_centi' => $score, 'passed' => $this->marking->passed($test, $score, $attempt->full_centi)])->save();
    }

    /**
     * Which questions, in what order, with option order and marks.
     *
     * @return list<array{q: string, m: int, o: list<string>}>
     */
    private function paper(Organization $company, OnlineTest $test): array
    {
        if ($test->question_mode === 'random') {
            $unit = Organization::query()->find($test->unit_id) ?? $company;
            $items = collect();
            foreach (Question::DIFFICULTIES as $difficulty) {
                $need = (int) $test->{'draw_'.$difficulty};
                if ($need > 0) {
                    $ids = $this->questions->bank($company, $unit)->where('level_id', $test->level_id)->where('subject_id', $test->subject_id)
                        ->where('is_active', true)->where('difficulty', $difficulty)->pluck('id')->shuffle()->take($need);
                    $items = $items->merge($ids->map(fn ($id) => ['q' => (string) $id, 'm' => (int) $test->marks_each_centi]));
                }
            }
        } else {
            $items = $this->tests->picked($company, $test)->map(fn ($row) => ['q' => $row->question_id, 'm' => $row->marks_centi]);
        }
        if ($items->isEmpty()) {
            throw OnlineExamException::noQuestions();
        }
        if ($test->shuffle_questions) {
            $items = $items->shuffle();
        }
        $options = $this->place->query(QuestionOption::class, $company)->whereIn('question_id', $items->pluck('q'))->orderBy('sort_order')->get(['id', 'question_id'])->groupBy('question_id');

        return $items->map(function (array $item) use ($options, $test) {
            $ids = ($options[$item['q']] ?? collect())->pluck('id')->map(fn ($id) => (string) $id);

            return [...$item, 'o' => ($test->shuffle_options ? $ids->shuffle() : $ids)->values()->all()];
        })->values()->all();
    }

    /**
     * What one answer holds, checked against the question.
     *
     * @param  array{q: string, m: int, o: list<string>}  $item
     * @param  array<string, mixed>  $data
     * @return array{option_ids: list<string>|null, text: string|null}
     */
    private function value(Question $question, array $item, array $data): array
    {
        if (in_array($question->type, Question::CHOICE_TYPES, true)) {
            $chosen = array_values(array_unique($data['option_ids'] ?? []));
            if (array_diff($chosen, $item['o']) !== [] || ($question->type === 'single' && count($chosen) > 1)) {
                throw ValidationException::withMessages(['option_ids' => __('online_exam::exams.validation.option_ids')]);
            }

            return ['option_ids' => $chosen, 'text' => null];
        }
        $text = isset($data['text']) ? trim((string) $data['text']) : null;
        if ($question->type === 'true_false' && ! in_array($text, [null, '', 'true', 'false'], true)) {
            throw ValidationException::withMessages(['text' => __('online_exam::exams.validation.true_false')]);
        }

        return ['option_ids' => null, 'text' => $text === '' ? null : $text];
    }

    private function checkKey(Attempt $attempt, string $key): void
    {
        if (! hash_equals($attempt->session_hash, hash('sha256', $key))) {
            throw OnlineExamException::sessionMoved();
        }
    }

    private function locked(Organization $company, Attempt $attempt): Attempt
    {
        return $this->place->query(Attempt::class, $company)->whereKey($attempt->getKey())->lockForUpdate()->firstOrFail();
    }
}
