<?php

namespace Modules\EducationLectures\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationLectures\Events\HomeworkChecked;
use Modules\EducationLectures\Events\HomeworkGiven;
use Modules\EducationLectures\Exceptions\LectureException;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\HomeworkFile;
use Modules\EducationLectures\Models\Submission;

/**
 * Homework: given, answered and checked.
 *
 * - Who gives it is who may post lectures for that subject of the section
 *   (Lectures::mayPost); who manages lectures gives it anywhere.
 * - Published, the section's students see it in the portal; closed, it
 *   takes no more answers; withdrawn (with a reason) it is gone from the
 *   portal but stays on the list. Only a draft is deleted.
 * - One answer per student, sent by the student themselves. After the due
 *   day (the institution's local day) an answer is marked late, or refused
 *   when the rule education_lectures.late_submission_allowed is off. The
 *   student may change it until the teacher checks it.
 * - The teacher gives marks (up to the full marks) and a comment on the
 *   same screen, or sends it back to do again. Every check is audited.
 */
class Homeworks
{
    /** Minutes a file link works. */
    public const LINK_MINUTES = 10;

    public function __construct(
        private Classroom $classroom,
        private Lectures $lectures,
        private AcademicDirectory $academic,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private Uploads $uploads,
    ) {}

    /** Whether a person may change, publish or check this homework (who manages, or who gave it while they still teach it). */
    public function mayChange(Organization $company, Organization $unit, User $user, Homework $homework): bool
    {
        return Gate::forUser($user)->allows('education_lectures.manage', $unit)
            || ($homework->posted_by === $user->getKey() && $this->lectures->mayPost($company, $unit, $user, $homework->section_id, $homework->subject_id));
    }

    /**
     * Give (homework null) or change homework. A resent one with the same
     * op_id answers with the homework it made.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Organization $company, Organization $unit, ?Homework $homework, array $data, User $actor): Homework
    {
        if ($homework === null && ($data['op_id'] ?? null) !== null) {
            $done = $this->classroom->query(Homework::class, $company)->where('op_id', $data['op_id'])->first();
            if ($done !== null) {
                return $done;
            }
        }
        if ($homework === null) {
            $section = $this->placeFor($company, $unit, $actor, $data['section_id'], $data['subject_id']);
        } elseif (! $this->mayChange($company, $unit, $actor, $homework)) {
            throw LectureException::notYourSubject();
        }
        $givenOn = $data['given_on'] ?? $homework?->given_on->toDateString() ?? $this->classroom->today($company)->toDateString();
        $dueOn = $data['due_on'] ?? $homework?->due_on->toDateString();
        if ($dueOn < $givenOn) {
            throw ValidationException::withMessages(['due_on' => __('education_lectures::homework.validation.due_before_given')]);
        }

        return $this->classroom->transaction($company, function () use ($company, $homework, $data, $actor, $givenOn) {
            if ($homework !== null) {
                $homework = $this->locked($company, $homework, (int) $data['base_version']);
                if ($homework->status === 'withdrawn') {
                    throw LectureException::wrongStatus($homework->status);
                }
                if (array_key_exists('full_marks', $data) && $data['full_marks'] !== $homework->full_marks && $this->checkedMarks($company, $homework) > (int) ($data['full_marks'] ?? 0)) {
                    throw ValidationException::withMessages(['full_marks' => __('education_lectures::homework.validation.full_marks_below_given')]);
                }
                $old = $homework->only(['title', 'body', 'given_on', 'due_on', 'full_marks']);
                $homework->fill(array_intersect_key($data, array_flip(['title', 'body', 'given_on', 'due_on', 'full_marks'])));
                $homework->version++;
            } else {
                $old = null;
                $section = $this->academic->section($company, $data['section_id']);
                $teacher = collect($this->academic->subjectTeachers($company, [$data['section_id']]))->firstWhere('subject_id', $data['subject_id']);
                $homework = new Homework([
                    'organization_id' => $company->getKey(), 'unit_id' => $section['unit_id'], 'session_id' => $section['session_id'],
                    'section_id' => $data['section_id'], 'subject_id' => $data['subject_id'], 'teacher_id' => $teacher['teacher_id'] ?? null,
                    'posted_by' => $actor->getKey(), 'title' => $data['title'], 'body' => $data['body'] ?? null,
                    'given_on' => $givenOn, 'due_on' => $data['due_on'], 'full_marks' => $data['full_marks'] ?? null, 'op_id' => $data['op_id'] ?? null,
                ]);
            }
            $homework->save();
            $this->audit->record(
                $old === null ? 'education_lectures.homework_created' : 'education_lectures.homework_updated',
                $homework,
                old: $old === null ? [] : $this->dated($old),
                new: $this->dated($homework->only(['section_id', 'subject_id', 'title', 'given_on', 'due_on', 'full_marks', 'status'])),
                actor: $actor,
                organizationId: $company->getKey(),
            );

            return $homework;
        });
    }

    public function publish(Organization $company, Organization $unit, Homework $homework, int $baseVersion, User $actor): Homework
    {
        return $this->move($company, $unit, $homework, $baseVersion, ['draft'], 'published', $actor, 'education_lectures.homework_published');
    }

    /** No more answers (those already sent are still checked). */
    public function close(Organization $company, Organization $unit, Homework $homework, int $baseVersion, User $actor): Homework
    {
        return $this->move($company, $unit, $homework, $baseVersion, ['published'], 'closed', $actor, 'education_lectures.homework_closed');
    }

    public function reopen(Organization $company, Organization $unit, Homework $homework, int $baseVersion, User $actor): Homework
    {
        return $this->move($company, $unit, $homework, $baseVersion, ['closed'], 'published', $actor, 'education_lectures.homework_reopened');
    }

    public function withdraw(Organization $company, Organization $unit, Homework $homework, int $baseVersion, string $reason, User $actor): Homework
    {
        return $this->move($company, $unit, $homework, $baseVersion, ['published', 'closed'], 'withdrawn', $actor, 'education_lectures.homework_withdrawn', $reason);
    }

    /** A draft goes away with its files (nobody has seen it). */
    public function deleteDraft(Organization $company, Organization $unit, Homework $homework, User $actor): void
    {
        if (! $this->mayChange($company, $unit, $actor, $homework)) {
            throw LectureException::notYourSubject();
        }
        if ($homework->status !== 'draft') {
            throw LectureException::wrongStatus($homework->status);
        }
        $this->classroom->transaction($company, function () use ($company, $homework, $actor) {
            $files = $this->classroom->query(HomeworkFile::class, $company)->where('homework_id', $homework->getKey())->get();
            $this->audit->record('education_lectures.homework_deleted', $homework, old: $this->dated($homework->only(['section_id', 'subject_id', 'title', 'due_on'])), actor: $actor, organizationId: $company->getKey());
            $this->classroom->query(HomeworkFile::class, $company)->where('homework_id', $homework->getKey())->delete();
            $homework->delete();
            foreach ($files as $file) {
                Storage::disk('local')->delete($file->path);
            }
        });
    }

    /** The teacher's file of a homework (count and size by the lecture file rules). */
    public function addFile(Organization $company, Organization $unit, Homework $homework, UploadedFile $upload, User $actor): HomeworkFile
    {
        if (! $this->mayChange($company, $unit, $actor, $homework)) {
            throw LectureException::notYourSubject();
        }
        if (! in_array($homework->status, ['draft', 'published'], true)) {
            throw LectureException::wrongStatus($homework->status);
        }
        $file = $this->store($company, $unit, $homework, null, $upload, $actor);
        $this->audit->record('education_lectures.homework_file_added', $homework, new: ['file' => $file->name, 'size_bytes' => $file->size_bytes], actor: $actor, organizationId: $company->getKey());

        return $file;
    }

    public function removeFile(Organization $company, Organization $unit, Homework $homework, HomeworkFile $file, User $actor): void
    {
        if (! $this->mayChange($company, $unit, $actor, $homework)) {
            throw LectureException::notYourSubject();
        }
        if (! in_array($homework->status, ['draft', 'published'], true)) {
            throw LectureException::wrongStatus($homework->status);
        }
        $this->audit->record('education_lectures.homework_file_removed', $homework, old: ['file' => $file->name], actor: $actor, organizationId: $company->getKey());
        $file->delete();
        Storage::disk('local')->delete($file->path);
    }

    /**
     * A student sends (or changes) their answer. A resent first answer with
     * the same op_id is the same answer; a change names the version it saw.
     *
     * @param  array<string, mixed>  $data
     */
    public function submit(Organization $company, string $studentId, Homework $homework, array $data, User $actor): Submission
    {
        $existing = $this->classroom->query(Submission::class, $company)->where('homework_id', $homework->getKey())->where('student_id', $studentId)->first();
        if ($existing !== null && ! isset($data['base_version']) && ($data['op_id'] ?? null) !== null && $existing->op_id === $data['op_id']) {
            return $existing;
        }
        $isLate = $this->checkOpen($company, $homework);

        return $this->classroom->transaction($company, function () use ($company, $studentId, $homework, $data, $actor, $existing, $isLate) {
            if ($existing !== null) {
                $submission = $this->classroom->query(Submission::class, $company)->whereKey($existing->getKey())->lockForUpdate()->firstOrFail();
                if (! isset($data['base_version']) || $submission->version !== (int) $data['base_version']) {
                    throw LectureException::versionConflict(['version' => $submission->version]);
                }
                if ($submission->status === 'checked') {
                    throw LectureException::alreadyChecked();
                }
                $submission->body = $data['body'] ?? null;
                $submission->version++;
            } else {
                $submission = new Submission([
                    'organization_id' => $company->getKey(), 'homework_id' => $homework->getKey(), 'student_id' => $studentId,
                    'body' => $data['body'] ?? null, 'op_id' => $data['op_id'] ?? null,
                ]);
            }
            $submission->fill(['submitted_by' => $actor->getKey(), 'submitted_at' => now(), 'is_late' => $isLate, 'status' => 'submitted']);
            $submission->save();
            $this->audit->record($existing === null ? 'education_lectures.submission_sent' : 'education_lectures.submission_changed', $submission,
                new: ['homework_id' => $homework->getKey(), 'is_late' => $isLate], actor: $actor, organizationId: $company->getKey());

            return $submission;
        });
    }

    /** A student's file to their answer: the answer is sent again (time and late flag). */
    public function addSubmissionFile(Organization $company, Organization $unit, Homework $homework, Submission $submission, UploadedFile $upload, User $actor): HomeworkFile
    {
        if ($submission->status === 'checked') {
            throw LectureException::alreadyChecked();
        }
        $isLate = $this->checkOpen($company, $homework);
        $file = $this->store($company, $unit, $homework, $submission, $upload, $actor);
        $submission->forceFill(['submitted_at' => now(), 'is_late' => $isLate, 'status' => 'submitted', 'version' => $submission->version + 1])->save();
        $this->audit->record('education_lectures.submission_file_added', $submission, new: ['file' => $file->name, 'size_bytes' => $file->size_bytes], actor: $actor, organizationId: $company->getKey());

        return $file;
    }

    public function removeSubmissionFile(Organization $company, Homework $homework, Submission $submission, HomeworkFile $file, User $actor): void
    {
        if ($submission->status === 'checked') {
            throw LectureException::alreadyChecked();
        }
        $this->checkOpen($company, $homework);
        $this->audit->record('education_lectures.submission_file_removed', $submission, old: ['file' => $file->name], actor: $actor, organizationId: $company->getKey());
        $file->delete();
        $submission->forceFill(['version' => $submission->version + 1])->save();
        Storage::disk('local')->delete($file->path);
    }

    /**
     * The teacher's marks and comment, or "do it again" (redo). Marks only
     * when the homework has full marks, and never above them.
     *
     * @param  array{marks?: int|null, comment?: string|null, redo?: bool, base_version: int}  $data
     */
    public function check(Organization $company, Organization $unit, Homework $homework, Submission $submission, array $data, User $actor): Submission
    {
        if (! $this->mayChange($company, $unit, $actor, $homework)) {
            throw LectureException::notYourSubject();
        }
        if ($homework->status === 'withdrawn') {
            throw LectureException::wrongStatus($homework->status);
        }
        $marks = $data['marks'] ?? null;
        if ($marks !== null && ($homework->full_marks === null || $marks > $homework->full_marks)) {
            throw ValidationException::withMessages(['marks' => $homework->full_marks === null
                ? __('education_lectures::homework.validation.no_full_marks')
                : __('education_lectures::homework.validation.marks_over', ['max' => $homework->full_marks])]);
        }
        $redo = (bool) ($data['redo'] ?? false);

        $submission = $this->classroom->transaction($company, function () use ($company, $submission, $data, $actor, $marks, $redo) {
            $submission = $this->classroom->query(Submission::class, $company)->whereKey($submission->getKey())->lockForUpdate()->firstOrFail();
            if ($submission->version !== (int) $data['base_version']) {
                throw LectureException::versionConflict(['version' => $submission->version]);
            }
            $old = $submission->only(['status', 'marks', 'comment']);
            $submission->fill([
                'status' => $redo ? 'redo' : 'checked', 'marks' => $redo ? null : $marks, 'comment' => $data['comment'] ?? null,
                'checked_by' => $actor->getKey(), 'checked_at' => now(),
            ]);
            $submission->version++;
            $submission->save();
            $this->audit->record('education_lectures.submission_checked', $submission, old: $old, new: $submission->only(['status', 'marks', 'comment']), actor: $actor, organizationId: $company->getKey());

            return $submission;
        });
        HomeworkChecked::dispatch((string) $company->getKey(), (string) $submission->getKey());

        return $submission;
    }

    /** A link that opens the file for a few minutes (routes/web.php of the module). */
    public function link(HomeworkFile $file): string
    {
        return URL::temporarySignedRoute('education_lectures.homework_files.download', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $file->organization_id,
            'file' => $file->getKey(),
        ], absolute: false);
    }

    /** Whether the due day is over at the institution. */
    public function isPastDue(Organization $company, Homework $homework): bool
    {
        return $this->classroom->today($company)->toDateString() > $homework->due_on->toDateString();
    }

    /**
     * The section of a new homework, after checking it is at this unit, the
     * subject is taught there, and the person may give it.
     *
     * @return array<string, mixed>
     */
    private function placeFor(Organization $company, Organization $unit, User $actor, string $sectionId, string $subjectId): array
    {
        $section = $this->academic->section($company, $sectionId);
        if ($section === null || ! in_array($section['unit_id'], $this->classroom->subtreeIds($unit), true)) {
            throw LectureException::notFound('section');
        }
        $taught = array_column($this->academic->curriculum($company, $section['level_id'], $section['session_id']), 'subject_id');
        if (! in_array($subjectId, $taught, true)) {
            throw LectureException::subjectNotInSection();
        }
        if (! $this->lectures->mayPost($company, $unit, $actor, $sectionId, $subjectId)) {
            throw LectureException::notYourSubject();
        }

        return $section;
    }

    /** The homework takes answers now; true when the answer is late. */
    private function checkOpen(Organization $company, Homework $homework): bool
    {
        if ($homework->status !== 'published') {
            throw LectureException::homeworkClosed();
        }
        $late = $this->isPastDue($company, $homework);
        if ($late && ! $this->rules->get('education_lectures.late_submission_allowed', $this->contexts->forOrganization($this->unitOf($homework, $company)))) {
            throw LectureException::tooLate($homework->due_on->toDateString());
        }

        return $late;
    }

    private function store(Organization $company, Organization $unit, Homework $homework, ?Submission $submission, UploadedFile $upload, User $actor): HomeworkFile
    {
        $context = $this->contexts->forOrganization($unit);
        $maxKb = (int) $this->rules->get('education_lectures.max_file_kb', $context);
        $maxFiles = (int) $this->rules->get('education_lectures.max_files', $context);
        $count = $this->classroom->query(HomeworkFile::class, $company)->where('homework_id', $homework->getKey())
            ->where('submission_id', $submission?->getKey())->count();
        if ($count >= $maxFiles) {
            throw LectureException::tooManyFiles($maxFiles);
        }
        $folder = $submission === null ? $homework->getKey() : "{$homework->getKey()}/{$submission->getKey()}";
        $stored = $this->uploads->store("homework/{$company->getKey()}/{$folder}", $upload, $maxKb);

        return $this->classroom->query(HomeworkFile::class, $company)->create([
            'organization_id' => $company->getKey(), 'homework_id' => $homework->getKey(), 'submission_id' => $submission?->getKey(),
            ...$stored, 'created_by' => $actor->getKey(),
        ]);
    }

    /**
     * @param  list<string>  $from
     */
    private function move(Organization $company, Organization $unit, Homework $homework, int $baseVersion, array $from, string $to, User $actor, string $action, ?string $reason = null): Homework
    {
        if (! $this->mayChange($company, $unit, $actor, $homework)) {
            throw LectureException::notYourSubject();
        }
        $first = $homework->published_at === null;
        $homework = $this->classroom->transaction($company, function () use ($company, $homework, $baseVersion, $from, $to, $actor, $action, $reason) {
            $homework = $this->locked($company, $homework, $baseVersion);
            if (! in_array($homework->status, $from, true)) {
                throw LectureException::wrongStatus($homework->status);
            }
            $old = $homework->status;
            $homework->status = $to;
            if ($to === 'published' && $homework->published_at === null) {
                $homework->published_at = now();
            }
            if ($to === 'withdrawn') {
                $homework->withdrawn_by = $actor->getKey();
                $homework->withdrawn_reason = $reason;
            }
            $homework->version++;
            $homework->save();
            $this->audit->record($action, $homework, old: ['status' => $old], new: ['status' => $to], reason: $reason, actor: $actor, organizationId: $company->getKey());

            return $homework;
        });
        if ($to === 'published' && $first) {
            HomeworkGiven::dispatch((string) $company->getKey(), (string) $homework->getKey());
        }

        return $homework;
    }

    private function locked(Organization $company, Homework $homework, int $baseVersion): Homework
    {
        $homework = $this->classroom->query(Homework::class, $company)->whereKey($homework->getKey())->lockForUpdate()->firstOrFail();
        if ($homework->version !== $baseVersion) {
            throw LectureException::versionConflict(['version' => $homework->version]);
        }

        return $homework;
    }

    /** The highest marks already given (full marks may not drop below them). */
    private function checkedMarks(Organization $company, Homework $homework): int
    {
        return (int) $this->classroom->query(Submission::class, $company)->where('homework_id', $homework->getKey())->max('marks');
    }

    private function unitOf(Homework $homework, Organization $company): Organization
    {
        return Organization::query()->find($homework->unit_id) ?? $company;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function dated(array $values): array
    {
        return array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value, $values);
    }
}
