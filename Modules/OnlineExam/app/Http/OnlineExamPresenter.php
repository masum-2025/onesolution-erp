<?php

namespace Modules\OnlineExam\Http;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\OnlineExam\Models\Answer;
use Modules\OnlineExam\Models\Attempt;
use Modules\OnlineExam\Models\Instruction;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Models\Question;
use Modules\OnlineExam\Models\QuestionOption;
use Modules\OnlineExam\Services\Attempts;
use Modules\OnlineExam\Services\Questions;
use Modules\OnlineExam\Services\Tests;

/**
 * What the screens get. Right answers are in a question only for staff and
 * in a try's review only when the test allows it; a try under way never
 * carries them.
 */
class OnlineExamPresenter
{
    public function __construct(private Questions $questions, private Tests $tests, private Attempts $attempts) {}

    /** @return array<string, mixed> */
    public function instruction(Instruction $instruction): array
    {
        return [...$instruction->only(['id', 'unit_id', 'title', 'body', 'is_active', 'version']), 'updated_at' => $instruction->updated_at?->toIso8601String()];
    }

    /**
     * @param  Collection<int, QuestionOption>  $options
     * @return array<string, mixed>
     */
    public function question(Question $question, Collection $options, array $extra = []): array
    {
        return [
            ...$question->only(['id', 'unit_id', 'level_id', 'subject_id', 'difficulty', 'type', 'body', 'marks_centi', 'explanation', 'is_active', 'version']),
            'image_url' => $this->questions->imageLink($question),
            'options' => $options->map(fn (QuestionOption $option) => $option->only(['id', 'body', 'is_correct']))->values()->all(),
            'correct_value' => $question->type === 'true_false' ? (bool) ($question->answer_key['value'] ?? false) : null,
            'accepted' => $question->type === 'fill_blank' ? ($question->answer_key['accepted'] ?? []) : null,
            ...$extra,
        ];
    }

    /** @return array<string, mixed> */
    public function test(Organization $company, OnlineTest $test, array $extra = []): array
    {
        return [
            ...$test->only(['id', 'unit_id', 'session_id', 'level_id', 'subject_id', 'instruction_id', 'title', 'note', 'minutes', 'max_attempts', 'pass_type', 'pass_percent',
                'pass_marks_centi', 'negative_percent', 'shuffle_questions', 'shuffle_options', 'question_mode', 'draw_easy', 'draw_medium', 'draw_hard', 'marks_each_centi',
                'show_answers', 'status', 'exam_part_id', 'version']),
            'opens_at' => $test->opens_at->toIso8601String(),
            'closes_at' => $test->closes_at->toIso8601String(),
            'published_at' => $test->published_at?->toIso8601String(),
            'sent_to_paper_at' => $test->sent_to_paper_at?->toIso8601String(),
            'section_ids' => $this->tests->sectionIds($company, $test),
            'full_marks_centi' => $this->tests->fullMarks($company, $test),
            'is_open' => $this->tests->isOpen($test),
            ...$extra,
        ];
    }

    /** @return array<string, mixed> */
    public function attempt(Attempt $attempt): array
    {
        return [
            ...$attempt->only(['id', 'test_id', 'student_id', 'number', 'status', 'finished_by', 'score_centi', 'full_centi', 'passed', 'version']),
            'started_at' => $attempt->started_at->toIso8601String(),
            'due_at' => $attempt->due_at->toIso8601String(),
            'finished_at' => $attempt->finished_at?->toIso8601String(),
        ];
    }

    /**
     * The paper of a try in its order. With review: marks per answer, and
     * the right answers and explanations when shown.
     *
     * @return list<array<string, mixed>>
     */
    public function paper(Organization $company, Attempt $attempt, bool $review, bool $showRight): array
    {
        [$questions, $options, $answers] = $this->attempts->parts($company, $attempt);

        return collect($attempt->paper)->filter(fn (array $item) => isset($questions[$item['q']]))->map(function (array $item) use ($questions, $options, $answers, $review, $showRight) {
            /** @var Question $question */
            $question = $questions[$item['q']];
            /** @var Answer|null $answer */
            $answer = $answers[$item['q']] ?? null;
            $byId = collect($options[$item['q']] ?? [])->keyBy('id');
            $row = [
                'question_id' => $question->getKey(), 'type' => $question->type, 'body' => $question->body, 'marks_centi' => (int) $item['m'],
                'image_url' => $this->questions->imageLink($question),
                'options' => collect($item['o'])->filter(fn ($id) => isset($byId[$id]))->map(fn ($id) => ['id' => $id, 'body' => $byId[$id]->body])->values()->all(),
                'answer' => $answer === null ? null : ['option_ids' => $answer->option_ids, 'text' => $answer->text, 'seq' => $answer->seq],
            ];
            if ($review) {
                $row['awarded_centi'] = $answer?->marks_centi ?? ($question->type === 'short' && $answer !== null ? null : 0);
                $row['is_correct'] = $answer?->is_correct;
            }
            if ($review && $showRight) {
                $row['right'] = [
                    'option_ids' => $byId->where('is_correct', true)->keys()->values()->all(),
                    'value' => $question->type === 'true_false' ? (bool) ($question->answer_key['value'] ?? false) : null,
                    'accepted' => $question->type === 'fill_blank' ? ($question->answer_key['accepted'] ?? []) : null,
                ];
                $row['explanation'] = $question->explanation;
            }

            return $row;
        })->values()->all();
    }
}
