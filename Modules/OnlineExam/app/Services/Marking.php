<?php

namespace Modules\OnlineExam\Services;

use App\Platform\Support\Digits;
use Modules\OnlineExam\Models\Answer;
use Modules\OnlineExam\Models\OnlineTest;
use Modules\OnlineExam\Models\Question;
use Modules\OnlineExam\Models\QuestionOption;

/**
 * Marks an answer by itself (all in hundredths):
 * - single, true/false: right, the question's marks; wrong, minus the
 *   test's negative percentage of them; blank, zero.
 * - multi: right only when exactly the right options are chosen (no part marks).
 * - fill in the blank: right when it matches one accepted answer, ignoring
 *   case, spaces and Bangla or Latin digits (৫ = 5).
 * - short: a teacher marks it (null here); a blank one is zero.
 * The score is never below zero; pass by percentage or by marks.
 */
class Marking
{
    /**
     * @param  iterable<QuestionOption>  $options
     * @return array{marks: ?int, correct: ?bool}
     */
    public function mark(Question $question, iterable $options, ?Answer $answer, int $marks, int $negativePercent): array
    {
        if ($this->isBlank($question, $answer)) {
            return ['marks' => 0, 'correct' => null];
        }
        $correct = match ($question->type) {
            'single', 'multi' => $this->sameSet($answer->option_ids ?? [], collect($options)->where('is_correct', true)->pluck('id')->all()),
            'true_false' => $answer->text === (($question->answer_key['value'] ?? false) ? 'true' : 'false'),
            'fill_blank' => in_array(self::normal((string) $answer->text), array_map(self::normal(...), $question->answer_key['accepted'] ?? []), true),
            default => null,
        };
        if ($correct === null) {
            return ['marks' => null, 'correct' => null];
        }

        return ['marks' => $correct ? $marks : -intdiv($marks * $negativePercent, 100), 'correct' => $correct];
    }

    public function isBlank(Question $question, ?Answer $answer): bool
    {
        return $answer === null || (in_array($question->type, Question::CHOICE_TYPES, true) ? ($answer->option_ids ?? []) === [] : trim((string) $answer->text) === '');
    }

    public function passed(OnlineTest $test, int $score, int $full): bool
    {
        return $test->pass_type === 'percent'
            ? $full > 0 && $score * 100 >= (int) $test->pass_percent * $full
            : $score >= (int) $test->pass_marks_centi;
    }

    /** Lower case, one space, Latin digits, no space at the ends. */
    public static function normal(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', Digits::latin($text))));
    }

    /**
     * @param  list<string>  $chosen
     * @param  list<string>  $right
     */
    private function sameSet(array $chosen, array $right): bool
    {
        sort($chosen);
        sort($right);

        return $right !== [] && array_values(array_unique($chosen)) === array_values($right);
    }
}
