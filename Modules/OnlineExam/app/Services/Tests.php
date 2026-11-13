<?php

namespace Modules\OnlineExam\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Education\Directory\AcademicDirectory;
use Modules\OnlineExam\Events\TestPublished;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Models\Instruction;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Models\Question;
use Modules\OnlineExam\Models\TestQuestion;
use Modules\OnlineExam\Models\TestSection;

/**
 * Online tests.
 *
 * - A test is for one subject of a class, for one or more of its sections
 *   in one session; a teacher sets one only for sections where they teach
 *   that subject (online_exam.manage: any).
 * - Fixed: questions picked from the bank, each with its marks (the
 *   question's own by default). Random: each student draws so many easy,
 *   medium and hard questions from the bank, each worth the same marks.
 * - Draft → published (students see it; it opens and closes at its times)
 *   → closed (no new tries; tries under way end at once). Published, only
 *   the title, note, instruction, closing time and when answers are shown
 *   change. Only a draft is deleted.
 * - Defaults for new tests come from rules: tries (max_attempts_default),
 *   minutes (default_minutes) and when answers are shown (show_answers_after).
 */
class Tests
{
    /** What a published test may still change. */
    private const LIVE_FIELDS = ['title', 'note', 'instruction_id', 'closes_at', 'show_answers'];

    private const SETTINGS = ['title', 'note', 'instruction_id', 'minutes', 'opens_at', 'closes_at', 'max_attempts', 'pass_type', 'pass_percent', 'pass_marks_centi',
        'negative_percent', 'shuffle_questions', 'shuffle_options', 'question_mode', 'draw_easy', 'draw_medium', 'draw_hard', 'marks_each_centi', 'show_answers'];

    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private Questions $questions,
        private AcademicDirectory $academic,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return list<string> */
    public function sectionIds(Organization $company, OnlineTest $test): array
    {
        return $this->place->query(TestSection::class, $company)->where('test_id', $test->getKey())->pluck('section_id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return Collection<int, TestQuestion> */
    public function picked(Organization $company, OnlineTest $test): Collection
    {
        return $this->place->query(TestQuestion::class, $company)->where('test_id', $test->getKey())->orderBy('sort_order')->get();
    }

    /** Full marks (hundredths) of every try. */
    public function fullMarks(Organization $company, OnlineTest $test): int
    {
        return $test->question_mode === 'random'
            ? ($test->draw_easy + $test->draw_medium + $test->draw_hard) * (int) $test->marks_each_centi
            : (int) $this->picked($company, $test)->sum('marks_centi');
    }

    public function mayChange(Organization $company, Organization $unit, User $user, OnlineTest $test): bool
    {
        return $this->teaching->mayWrite($company, $unit, $user, $test->level_id, $test->subject_id, $this->teaching->manages($unit, $user) ? null : $this->sectionIds($company, $test));
    }

    /**
     * Set (test null) or change a test.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Organization $company, Organization $unit, ?OnlineTest $test, array $data, User $actor): OnlineTest
    {
        if ($test === null && ($data['op_id'] ?? null) !== null) {
            $done = $this->place->query(OnlineTest::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        if ($test !== null && ! $this->mayChange($company, $unit, $actor, $test)) {
            throw OnlineExamException::notYourSubject();
        }
        foreach (['opens_at', 'closes_at'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = CarbonImmutable::parse($data[$field])->utc();
            }
        }
        $sections = $test === null || array_key_exists('section_ids', $data) ? $this->sections($company, $unit, $data['section_ids'] ?? [], $test) : null;
        $levelId = $sections[0]['level_id'] ?? $test?->level_id;
        $subjectId = $data['subject_id'] ?? $test?->subject_id;
        if ($sections !== null && ! $this->teaching->mayWrite($company, $unit, $actor, $levelId, $subjectId, $this->teaching->manages($unit, $actor) ? null : array_column($sections, 'id'))) {
            throw OnlineExamException::notYourSubject();
        }

        return $this->place->transaction($company, function () use ($company, $unit, $test, $data, $actor, $sections, $levelId, $subjectId) {
            $old = null;
            if ($test !== null) {
                $test = $this->locked($company, $test, (int) $data['base_version']);
                if ($test->status === 'closed') {
                    throw OnlineExamException::wrongStatus($test->status);
                }
                if ($test->status === 'published' && (array_diff(array_keys(array_intersect_key($data, array_flip([...self::SETTINGS, 'section_ids', 'subject_id', 'questions']))), self::LIVE_FIELDS) !== [])) {
                    throw OnlineExamException::wrongStatus($test->status);
                }
                $old = $this->dated($test->only([...self::SETTINGS, 'subject_id']));
                $test->fill(array_intersect_key($data, array_flip(self::SETTINGS)));
                if ($sections !== null) {
                    $test->fill(['level_id' => $levelId, 'session_id' => $sections[0]['session_id']]);
                }
                $test->subject_id = $subjectId;
                $test->version++;
            } else {
                $context = $this->contexts->forOrganization($unit);
                $test = new OnlineTest([
                    'organization_id' => $company->getKey(), 'unit_id' => $sections[0]['unit_id'], 'session_id' => $sections[0]['session_id'],
                    'level_id' => $levelId, 'subject_id' => $subjectId, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
                    'minutes' => (int) $this->rules->get('online_exam.default_minutes', $context),
                    'max_attempts' => (int) $this->rules->get('online_exam.max_attempts_default', $context),
                    'show_answers' => (string) $this->rules->get('online_exam.show_answers_after', $context),
                    'pass_type' => 'percent', 'pass_percent' => 40, 'shuffle_questions' => true, 'shuffle_options' => true,
                ]);
                $test->fill(array_intersect_key($data, array_flip(self::SETTINGS)));
            }
            $this->checkSettings($company, $unit, $test);
            $test->save();
            if ($sections !== null) {
                $this->place->query(TestSection::class, $company)->where('test_id', $test->getKey())->delete();
                foreach ($sections as $section) {
                    (new TestSection(['organization_id' => $company->getKey(), 'test_id' => $test->getKey(), 'section_id' => $section['id']]))->save();
                }
            }
            if (array_key_exists('questions', $data)) {
                $this->pick($company, $unit, $test, $data['questions'] ?? []);
            }
            $this->audit->record($old === null ? 'online_exam.test_created' : 'online_exam.test_updated', $test,
                old: $old ?? [], new: $this->dated($test->only([...self::SETTINGS, 'subject_id', 'status'])), actor: $actor, organizationId: $company->getKey());

            return $test;
        });
    }

    /** Students see it; questions (or enough in the bank to draw) and the marks are checked first. */
    public function publish(Organization $company, Organization $unit, OnlineTest $test, int $baseVersion, User $actor): OnlineTest
    {
        if (! $this->mayChange($company, $unit, $actor, $test)) {
            throw OnlineExamException::notYourSubject();
        }
        $published = $this->place->transaction($company, function () use ($company, $unit, $test, $baseVersion, $actor) {
            $test = $this->locked($company, $test, $baseVersion);
            if ($test->status !== 'draft') {
                throw OnlineExamException::wrongStatus($test->status);
            }
            $this->checkQuestions($company, $unit, $test);
            if ($test->closes_at->lessThanOrEqualTo(CarbonImmutable::now())) {
                throw ValidationException::withMessages(['closes_at' => __('online_exam::exams.validation.closes_passed')]);
            }
            $test->forceFill(['status' => 'published', 'published_at' => CarbonImmutable::now(), 'version' => $test->version + 1])->save();
            $this->audit->record('online_exam.test_published', $test, new: ['full_marks_centi' => $this->fullMarks($company, $test)], actor: $actor, organizationId: $company->getKey());

            return $test;
        });
        TestPublished::dispatch($company->getKey(), $published->getKey());

        return $published;
    }

    /** No new tries; tries under way end now and are marked. */
    public function close(Organization $company, Organization $unit, OnlineTest $test, int $baseVersion, User $actor, Attempts $attempts): OnlineTest
    {
        if (! $this->mayChange($company, $unit, $actor, $test)) {
            throw OnlineExamException::notYourSubject();
        }
        $closed = $this->place->transaction($company, function () use ($company, $test, $baseVersion, $actor) {
            $test = $this->locked($company, $test, $baseVersion);
            if ($test->status !== 'published') {
                throw OnlineExamException::wrongStatus($test->status);
            }
            $test->forceFill(['status' => 'closed', 'version' => $test->version + 1])->save();
            $this->audit->record('online_exam.test_closed', $test, actor: $actor, organizationId: $company->getKey());

            return $test;
        });
        foreach ($this->place->query(Attempt::class, $company)->where('test_id', $closed->getKey())->where('status', 'in_progress')->get() as $attempt) {
            $attempts->finish($company, $attempt, 'time');
        }

        return $closed;
    }

    public function deleteDraft(Organization $company, Organization $unit, OnlineTest $test, User $actor): void
    {
        if (! $this->mayChange($company, $unit, $actor, $test)) {
            throw OnlineExamException::notYourSubject();
        }
        if ($test->status !== 'draft') {
            throw OnlineExamException::wrongStatus($test->status);
        }
        $this->place->transaction($company, function () use ($company, $test, $actor) {
            $this->audit->record('online_exam.test_deleted', $test, old: $test->only(['title', 'subject_id']), actor: $actor, organizationId: $company->getKey());
            $this->place->query(TestQuestion::class, $company)->where('test_id', $test->getKey())->delete();
            $this->place->query(TestSection::class, $company)->where('test_id', $test->getKey())->delete();
            $test->delete();
        });
    }

    /** Whether the test is open for a try right now. */
    public function isOpen(OnlineTest $test, ?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now();

        return $test->status === 'published' && $at->greaterThanOrEqualTo($test->opens_at) && $at->lessThan($test->closes_at);
    }

    /** Whether the test's window is over (closed, or past its closing time). */
    public function isOver(OnlineTest $test): bool
    {
        return $test->status === 'closed' || ($test->status === 'published' && CarbonImmutable::now()->greaterThanOrEqualTo($test->closes_at));
    }

    /**
     * The chosen sections: one session and one class, at the unit or below.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private function sections(Organization $company, Organization $unit, array $ids, ?OnlineTest $test): array
    {
        $units = $this->place->subtreeIds($unit);
        $sections = [];
        foreach (array_values(array_unique($ids)) as $id) {
            $section = $this->academic->section($company, $id);
            if ($section === null || ! in_array($section['unit_id'], $units, true)) {
                throw OnlineExamException::notFound('section');
            }
            $sections[] = $section;
        }
        if ($sections === [] || count(array_unique(array_column($sections, 'level_id'))) > 1 || count(array_unique(array_column($sections, 'session_id'))) > 1) {
            throw ValidationException::withMessages(['section_ids' => __('online_exam::exams.validation.one_class')]);
        }

        return $sections;
    }

    private function checkSettings(Organization $company, Organization $unit, OnlineTest $test): void
    {
        $errors = [];
        if ($test->closes_at !== null && $test->opens_at !== null && $test->closes_at->lessThanOrEqualTo($test->opens_at)) {
            $errors['closes_at'] = __('online_exam::exams.validation.closes_before_opens');
        }
        if ($test->pass_type === 'percent' && ($test->pass_percent === null || $test->pass_percent > 100)) {
            $errors['pass_percent'] = __('online_exam::exams.validation.pass_percent');
        }
        if ($test->pass_type === 'marks' && $test->pass_marks_centi === null) {
            $errors['pass_marks_centi'] = __('online_exam::exams.validation.pass_marks');
        }
        if ($test->question_mode === 'random' && (($test->marks_each_centi ?? 0) < 1 || $test->draw_easy + $test->draw_medium + $test->draw_hard < 1)) {
            $errors['draw_easy'] = __('online_exam::exams.validation.draw');
        }
        if ($test->instruction_id !== null && ! $this->place->query(Instruction::class, $company)->whereKey($test->instruction_id)->whereIn('unit_id', $this->questions->bankUnits($unit))->exists()) {
            $errors['instruction_id'] = __('online_exam::exams.validation.instruction');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<array{question_id: string, marks_centi?: int|null}>  $items
     */
    private function pick(Organization $company, Organization $unit, OnlineTest $test, array $items): void
    {
        $ids = array_values(array_unique(array_column($items, 'question_id')));
        $found = $this->questions->bank($company, $unit)->whereKey($ids)->where('level_id', $test->level_id)->where('subject_id', $test->subject_id)->where('is_active', true)->get()->keyBy('id');
        if ($found->count() !== count($ids)) {
            throw ValidationException::withMessages(['questions' => __('online_exam::exams.validation.questions')]);
        }
        $this->place->query(TestQuestion::class, $company)->where('test_id', $test->getKey())->delete();
        $seen = [];
        foreach ($items as $index => $item) {
            if (isset($seen[$item['question_id']])) {
                continue;
            }
            $seen[$item['question_id']] = true;
            (new TestQuestion([
                'organization_id' => $company->getKey(), 'test_id' => $test->getKey(), 'question_id' => $item['question_id'],
                'marks_centi' => $item['marks_centi'] ?? $found[$item['question_id']]->marks_centi, 'sort_order' => $index,
            ]))->save();
        }
    }

    private function checkQuestions(Organization $company, Organization $unit, OnlineTest $test): void
    {
        if ($test->question_mode === 'fixed') {
            $picked = $this->picked($company, $test);
            $active = $this->place->query(Question::class, $company)->whereKey($picked->pluck('question_id'))->where('is_active', true)->count();
            if ($picked->isEmpty() || $active !== $picked->count()) {
                throw OnlineExamException::noQuestions();
            }

            return;
        }
        foreach (Question::DIFFICULTIES as $difficulty) {
            $need = (int) $test->{'draw_'.$difficulty};
            $have = $need === 0 ? 0 : $this->questions->bank($company, $unit)->where('level_id', $test->level_id)->where('subject_id', $test->subject_id)
                ->where('is_active', true)->where('difficulty', $difficulty)->count();
            if ($have < $need) {
                throw OnlineExamException::notEnoughQuestions($difficulty, $need, $have);
            }
        }
    }

    private function locked(Organization $company, OnlineTest $test, int $baseVersion): OnlineTest
    {
        $fresh = $this->place->query(OnlineTest::class, $company)->whereKey($test->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw OnlineExamException::versionConflict(['version' => $fresh->version]);
        }

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function dated(array $values): array
    {
        return array_map(fn ($value) => $value instanceof \DateTimeInterface ? CarbonImmutable::instance($value)->toIso8601String() : $value, $values);
    }
}
