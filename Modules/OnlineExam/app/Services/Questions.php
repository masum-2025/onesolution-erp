<?php

namespace Modules\OnlineExam\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\OnlineExam\Exceptions\OnlineExamException;
use Modules\OnlineExam\Models\Answer;
use Modules\OnlineExam\Models\Question;
use Modules\OnlineExam\Models\QuestionOption;
use Modules\OnlineExam\Models\TestQuestion;

/**
 * The question bank of a class's subject.
 *
 * - Written at a unit, a question is seen there, below it and above it up
 *   to the institution (a campus uses the institution's bank).
 * - Single answer: two to six options, exactly one right; multiple
 *   answers: at least one right; true/false: the right value; fill in the
 *   blank: one to ten accepted answers; short: a teacher marks it.
 * - Once a test uses a question, what it asks, its options, answer and
 *   marks stay as they are (results were worked out from them); it can
 *   still be switched off, and its difficulty and explanation changed.
 *   A used question is never deleted.
 * - An image (JPEG, PNG, WebP by content, size by rule) on the private
 *   disk, opened through a short-lived signed link.
 */
class Questions
{
    /** Minutes an image link works (long enough for a test on a slow network). */
    public const LINK_MINUTES = 120;

    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * Questions seen from a unit: its own, below and above it.
     *
     * @return Builder<Question>
     */
    public function bank(Organization $company, Organization $unit): Builder
    {
        return $this->place->query(Question::class, $company)->whereIn('unit_id', $this->bankUnits($unit));
    }

    /** @return list<string> */
    public function bankUnits(Organization $unit): array
    {
        return array_values(array_unique([...$this->place->subtreeIds($unit), ...array_map('strval', $unit->ancestorIds())]));
    }

    public function used(Organization $company, Question $question): bool
    {
        return $this->place->query(TestQuestion::class, $company)->where('question_id', $question->getKey())->exists()
            || $this->place->query(Answer::class, $company)->where('question_id', $question->getKey())->exists();
    }

    /**
     * Write (question null) or change a question with its options.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Organization $company, Organization $unit, ?Question $question, array $data, User $actor): Question
    {
        if ($question === null && ($data['op_id'] ?? null) !== null) {
            $done = $this->place->query(Question::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        $levelId = $data['level_id'] ?? $question?->level_id;
        $subjectId = $data['subject_id'] ?? $question?->subject_id;
        if (! $this->teaching->mayWrite($company, $unit, $actor, $levelId, $subjectId)
            || ($question !== null && ! $this->teaching->mayWrite($company, $unit, $actor, $question->level_id, $question->subject_id))) {
            throw OnlineExamException::notYourSubject();
        }

        return $this->place->transaction($company, function () use ($company, $unit, $question, $data, $actor, $levelId, $subjectId) {
            $old = null;
            if ($question !== null) {
                $question = $this->place->query(Question::class, $company)->whereKey($question->getKey())->lockForUpdate()->firstOrFail();
                if ($question->version !== (int) $data['base_version']) {
                    throw OnlineExamException::versionConflict(['version' => $question->version]);
                }
                $content = ['level_id', 'subject_id', 'type', 'body', 'marks_centi', 'options', 'accepted', 'correct_value'];
                if ($this->used($company, $question) && $this->changesContent($company, $question, array_intersect_key($data, array_flip($content)))) {
                    throw OnlineExamException::questionInUse();
                }
                $old = $question->only(['type', 'difficulty', 'body', 'marks_centi', 'is_active']);
            }
            $type = $data['type'] ?? $question->type;
            $options = array_key_exists('options', $data) ? $data['options'] : null;
            $this->check($type, $options ?? ($question === null ? [] : $this->options($company, $question)->map(fn ($option) => $option->only(['body', 'is_correct']))->all()), $data, $question);

            $question ??= new Question(['organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null]);
            $question->fill([
                'level_id' => $levelId, 'subject_id' => $subjectId, 'type' => $type,
                ...array_intersect_key($data, array_flip(['difficulty', 'body', 'marks_centi', 'explanation', 'is_active'])),
                'answer_key' => $this->answerKey($type, $data, $question),
            ]);
            if ($question->exists) {
                $question->version++;
            }
            $question->save();
            if ($options !== null || ! in_array($type, Question::CHOICE_TYPES, true)) {
                $this->place->query(QuestionOption::class, $company)->where('question_id', $question->getKey())->delete();
                foreach (in_array($type, Question::CHOICE_TYPES, true) ? $options : [] as $index => $option) {
                    (new QuestionOption([
                        'organization_id' => $company->getKey(), 'question_id' => $question->getKey(),
                        'body' => trim($option['body']), 'is_correct' => (bool) ($option['is_correct'] ?? false), 'sort_order' => $index,
                    ]))->save();
                }
            }
            $this->audit->record($old === null ? 'online_exam.question_created' : 'online_exam.question_updated', $question,
                old: $old ?? [], new: $question->only(['level_id', 'subject_id', 'type', 'difficulty', 'body', 'marks_centi', 'is_active']),
                actor: $actor, organizationId: $company->getKey());

            return $question;
        });
    }

    /** An unused question goes away with its image; a used one is switched off instead. */
    public function delete(Organization $company, Organization $unit, Question $question, User $actor): void
    {
        if (! $this->teaching->mayWrite($company, $unit, $actor, $question->level_id, $question->subject_id)) {
            throw OnlineExamException::notYourSubject();
        }
        if ($this->used($company, $question)) {
            throw OnlineExamException::questionInUse();
        }
        $this->place->transaction($company, function () use ($company, $question, $actor) {
            $this->audit->record('online_exam.question_deleted', $question, old: $question->only(['level_id', 'subject_id', 'type', 'body']), actor: $actor, organizationId: $company->getKey());
            $this->place->query(QuestionOption::class, $company)->where('question_id', $question->getKey())->delete();
            $question->delete();
        });
        if ($question->image_path !== null) {
            Storage::disk('local')->delete($question->image_path);
        }
    }

    public function setImage(Organization $company, Organization $unit, Question $question, UploadedFile $upload, User $actor): Question
    {
        if (! $this->teaching->mayWrite($company, $unit, $actor, $question->level_id, $question->subject_id)) {
            throw OnlineExamException::notYourSubject();
        }
        if ($this->used($company, $question)) {
            throw OnlineExamException::questionInUse();
        }
        $maxKb = (int) $this->rules->get('online_exam.image_max_kb', $this->contexts->forOrganization($unit));
        if ($upload->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['image' => __('online_exam::exams.validation.image_size', ['max' => $maxKb])]);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (! isset(self::IMAGE_TYPES[$mime])) {
            throw OnlineExamException::badImage();
        }
        $path = (string) $upload->storeAs("online-exam/{$company->getKey()}/questions", Str::ulid().'.'.self::IMAGE_TYPES[$mime], 'local');
        $old = $question->image_path;
        $question->forceFill(['image_path' => $path, 'image_mime' => $mime, 'version' => $question->version + 1])->save();
        if ($old !== null) {
            Storage::disk('local')->delete($old);
        }
        $this->audit->record('online_exam.question_image_set', $question, new: ['size_bytes' => (int) $upload->getSize()], actor: $actor, organizationId: $company->getKey());

        return $question;
    }

    public function removeImage(Organization $company, Organization $unit, Question $question, User $actor): Question
    {
        if (! $this->teaching->mayWrite($company, $unit, $actor, $question->level_id, $question->subject_id)) {
            throw OnlineExamException::notYourSubject();
        }
        if ($this->used($company, $question)) {
            throw OnlineExamException::questionInUse();
        }
        if ($question->image_path !== null) {
            Storage::disk('local')->delete($question->image_path);
            $question->forceFill(['image_path' => null, 'image_mime' => null, 'version' => $question->version + 1])->save();
            $this->audit->record('online_exam.question_image_removed', $question, actor: $actor, organizationId: $company->getKey());
        }

        return $question;
    }

    /** A link that opens the question's image for a while (routes/web.php of the module). */
    public function imageLink(Question $question): ?string
    {
        return $question->image_path === null ? null : URL::temporarySignedRoute('online_exam.images.show', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $question->organization_id,
            'question' => $question->getKey(),
        ], absolute: false);
    }

    /** @return Collection<int, QuestionOption> */
    public function options(Organization $company, Question $question): Collection
    {
        return $this->place->query(QuestionOption::class, $company)->where('question_id', $question->getKey())->orderBy('sort_order')->get();
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @param  array<string, mixed>  $data
     */
    private function check(string $type, array $options, array $data, ?Question $question): void
    {
        $right = count(array_filter($options, fn (array $option) => (bool) ($option['is_correct'] ?? false)));
        $error = match (true) {
            in_array($type, Question::CHOICE_TYPES, true) && (count($options) < 2 || count($options) > 6) => ['options', 'options_count'],
            $type === 'single' && $right !== 1 => ['options', 'single_right'],
            $type === 'multi' && $right < 1 => ['options', 'multi_right'],
            $type === 'true_false' && ! array_key_exists('correct_value', $data) && ! isset($question?->answer_key['value']) => ['correct_value', 'correct_value'],
            $type === 'fill_blank' && ($data['accepted'] ?? $question?->answer_key['accepted'] ?? []) === [] => ['accepted', 'accepted'],
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages([$error[0] => __('online_exam::exams.validation.'.$error[1])]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function answerKey(string $type, array $data, Question $question): ?array
    {
        return match ($type) {
            'true_false' => ['value' => (bool) ($data['correct_value'] ?? $question->answer_key['value'] ?? false)],
            'fill_blank' => ['accepted' => array_values(array_unique(array_filter(array_map('trim', $data['accepted'] ?? $question->answer_key['accepted'] ?? []), 'strlen')))],
            default => null,
        };
    }

    /** @param  array<string, mixed>  $data */
    private function changesContent(Organization $company, Question $question, array $data): bool
    {
        foreach (['level_id', 'subject_id', 'type', 'body', 'marks_centi'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] != $question->{$field}) {
                return true;
            }
        }
        if (array_key_exists('options', $data)) {
            $now = $this->options($company, $question)->map(fn ($option) => [trim($option->body), $option->is_correct])->all();
            $new = array_map(fn (array $option) => [trim($option['body']), (bool) ($option['is_correct'] ?? false)], $data['options']);
            if ($now !== $new) {
                return true;
            }
        }

        return (array_key_exists('correct_value', $data) && (bool) $data['correct_value'] !== (bool) ($question->answer_key['value'] ?? false))
            || (array_key_exists('accepted', $data) && array_values($data['accepted']) !== ($question->answer_key['accepted'] ?? []));
    }
}
