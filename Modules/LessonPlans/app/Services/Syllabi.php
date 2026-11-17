<?php

namespace Modules\LessonPlans\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Education\Directory\AcademicDirectory;
use Modules\LessonPlans\Exceptions\LessonPlanException;
use Modules\LessonPlans\Models\Lesson;
use Modules\LessonPlans\Models\Progress;
use Modules\LessonPlans\Models\Syllabus;
use Modules\LessonPlans\Models\Topic;

/**
 * The syllabus of a subject for a class in a session: its lessons and
 * topics in order, and an optional file (PDF or a picture, recognised by
 * content, private, through a short signed link). Who writes it: see
 * Teaching::mayEditSyllabus. Anything already taught in a section is never
 * deleted. Creating, deleting and file changes are audited.
 */
class Syllabi
{
    /** Minutes a signed file link works. */
    private const LINK_MINUTES = 10;

    /** File types a syllabus file may be (by content). */
    public const MIME_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private Place $place,
        private Teaching $teaching,
        private AcademicDirectory $academic,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /**
     * Start a syllabus, optionally with a copy of another one's lessons and
     * topics (last session's, or another class's).
     *
     * @param  array{session_id: string, level_id: string, subject_id: string, note?: ?string, copy_from_id?: ?string}  $data
     */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Syllabus
    {
        $session = $this->academic->session($company, $data['session_id']) ?? throw LessonPlanException::notFound('session');
        $this->academic->level($company, $data['level_id']) ?? throw LessonPlanException::notFound('level');
        if (! in_array($data['subject_id'], array_column($this->academic->curriculum($company, $data['level_id'], $session['id']), 'subject_id'), true)) {
            throw LessonPlanException::notInCurriculum();
        }
        $this->mustEdit($company, $unit, $actor, $data['level_id'], $data['subject_id']);
        $existing = $this->place->query(Syllabus::class, $company)->where('session_id', $session['id'])
            ->where('level_id', $data['level_id'])->where('subject_id', $data['subject_id'])->value('id');
        if ($existing !== null) {
            throw LessonPlanException::syllabusExists((string) $existing);
        }
        $source = ($data['copy_from_id'] ?? null) === null ? null
            : ($this->place->query(Syllabus::class, $company)->whereKey($data['copy_from_id'])->first() ?? throw LessonPlanException::notFound('syllabus'));

        return $this->place->transaction($company, function () use ($company, $data, $session, $source, $actor) {
            $syllabus = $this->place->query(Syllabus::class, $company)->create([
                'organization_id' => $company->getKey(), 'session_id' => $session['id'], 'level_id' => $data['level_id'],
                'subject_id' => $data['subject_id'], 'note' => $this->clean($data['note'] ?? null), 'created_by' => $actor->getKey(),
            ]);
            $copied = $source === null ? 0 : $this->copy($company, $source, $syllabus);
            $this->audit->record('lesson_plans.syllabus_created', $syllabus, new: [
                'session_id' => $session['id'], 'level_id' => $data['level_id'], 'subject_id' => $data['subject_id'],
                'copied_from' => $source?->getKey(), 'topics_copied' => $copied,
            ], actor: $actor, organizationId: $company->getKey());

            return $syllabus;
        });
    }

    public function updateNote(Organization $company, Organization $unit, Syllabus $syllabus, ?string $note, int $baseVersion, User $actor): Syllabus
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        $this->checkVersion($syllabus, $baseVersion, ['note']);
        $syllabus->update(['note' => $this->clean($note), 'version' => $syllabus->version + 1]);

        return $syllabus;
    }

    /** Delete a syllabus nothing was taught from yet (its planned days go with it). */
    public function delete(Organization $company, Organization $unit, Syllabus $syllabus, User $actor): void
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        if ($this->place->query(Progress::class, $company)->where('syllabus_id', $syllabus->getKey())->whereNotNull('done_on')->exists()) {
            throw LessonPlanException::taught();
        }
        $this->place->transaction($company, function () use ($company, $syllabus, $actor) {
            foreach ([Progress::class, Topic::class, Lesson::class] as $model) {
                $this->place->query($model, $company)->where('syllabus_id', $syllabus->getKey())->delete();
            }
            $this->audit->record('lesson_plans.syllabus_deleted', $syllabus, old: $syllabus->only(['session_id', 'level_id', 'subject_id']), actor: $actor, organizationId: $company->getKey());
            $syllabus->delete();
        });
        if ($syllabus->file_path !== null) {
            Storage::disk('local')->delete($syllabus->file_path);
        }
    }

    /**
     * Add lessons at the end, one per title.
     *
     * @param  list<string>  $titles
     * @return list<Lesson>
     */
    public function addLessons(Organization $company, Organization $unit, Syllabus $syllabus, array $titles, User $actor): array
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        $next = (int) $this->place->query(Lesson::class, $company)->where('syllabus_id', $syllabus->getKey())->max('sort_order');

        return $this->place->transaction($company, fn () => array_map(fn (string $title) => $this->place->query(Lesson::class, $company)->create([
            'organization_id' => $company->getKey(), 'syllabus_id' => $syllabus->getKey(), 'title' => $this->title($title), 'sort_order' => ++$next,
        ]), $titles));
    }

    /** @param  array{title?: string, note?: ?string, sort_order?: int}  $data */
    public function updateLesson(Organization $company, Organization $unit, Syllabus $syllabus, Lesson $lesson, array $data, int $baseVersion, User $actor): Lesson
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        $this->checkVersion($lesson, $baseVersion, ['title', 'note', 'sort_order']);
        $changes = array_intersect_key($data, array_flip(['title', 'note', 'sort_order']));
        if (isset($changes['title'])) {
            $changes['title'] = $this->title($changes['title']);
        }
        if (array_key_exists('note', $changes)) {
            $changes['note'] = $this->clean($changes['note']);
        }
        $lesson->update([...$changes, 'version' => $lesson->version + 1]);

        return $lesson;
    }

    public function deleteLesson(Organization $company, Organization $unit, Syllabus $syllabus, Lesson $lesson, User $actor): void
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        $topics = $this->place->query(Topic::class, $company)->where('lesson_id', $lesson->getKey())->pluck('id')->all();
        if ($this->place->query(Progress::class, $company)->whereIn('topic_id', $topics)->whereNotNull('done_on')->exists()) {
            throw LessonPlanException::taught();
        }
        $this->place->transaction($company, function () use ($company, $lesson, $topics) {
            $this->place->query(Progress::class, $company)->whereIn('topic_id', $topics)->delete();
            $this->place->query(Topic::class, $company)->where('lesson_id', $lesson->getKey())->delete();
            $lesson->delete();
        });
    }

    /**
     * Add topics at the end of a lesson, one per title.
     *
     * @param  list<string>  $titles
     * @return list<Topic>
     */
    public function addTopics(Organization $company, Organization $unit, Syllabus $syllabus, Lesson $lesson, array $titles, ?int $periods, User $actor): array
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        $next = (int) $this->place->query(Topic::class, $company)->where('lesson_id', $lesson->getKey())->max('sort_order');

        return $this->place->transaction($company, fn () => array_map(fn (string $title) => $this->place->query(Topic::class, $company)->create([
            'organization_id' => $company->getKey(), 'syllabus_id' => $syllabus->getKey(), 'lesson_id' => $lesson->getKey(),
            'title' => $this->title($title), 'periods' => $periods, 'sort_order' => ++$next,
        ]), $titles));
    }

    /** @param  array{title?: string, note?: ?string, periods?: ?int, sort_order?: int, lesson_id?: string}  $data */
    public function updateTopic(Organization $company, Organization $unit, Syllabus $syllabus, Topic $topic, array $data, int $baseVersion, User $actor): Topic
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        $this->checkVersion($topic, $baseVersion, ['title', 'note', 'periods', 'sort_order', 'lesson_id']);
        $changes = array_intersect_key($data, array_flip(['title', 'note', 'periods', 'sort_order', 'lesson_id']));
        if (isset($changes['lesson_id']) && ! $this->place->query(Lesson::class, $company)->where('syllabus_id', $syllabus->getKey())->whereKey($changes['lesson_id'])->exists()) {
            throw LessonPlanException::notFound('lesson');
        }
        if (isset($changes['title'])) {
            $changes['title'] = $this->title($changes['title']);
        }
        if (array_key_exists('note', $changes)) {
            $changes['note'] = $this->clean($changes['note']);
        }
        $topic->update([...$changes, 'version' => $topic->version + 1]);

        return $topic;
    }

    public function deleteTopic(Organization $company, Organization $unit, Syllabus $syllabus, Topic $topic, User $actor): void
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        if ($this->place->query(Progress::class, $company)->where('topic_id', $topic->getKey())->whereNotNull('done_on')->exists()) {
            throw LessonPlanException::taught();
        }
        $this->place->transaction($company, function () use ($company, $topic) {
            $this->place->query(Progress::class, $company)->where('topic_id', $topic->getKey())->delete();
            $topic->delete();
        });
    }

    /** Put (or replace) the syllabus file: PDF or a picture, by content, up to lesson_plans.max_file_kb. */
    public function setFile(Organization $company, Organization $unit, Syllabus $syllabus, UploadedFile $upload, User $actor): Syllabus
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        $maxKb = (int) $this->rules->get('lesson_plans.max_file_kb', $this->contexts->forOrganization($unit));
        if ($upload->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => __('lesson_plans::lesson_plans.validation.file_size', ['max' => max(1, intdiv($maxKb, 1024))])]);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (! isset(self::MIME_TYPES[$mime])) {
            throw LessonPlanException::badFile();
        }
        $path = (string) $upload->storeAs('lesson-plans/'.$company->getKey(), Str::ulid().'.'.self::MIME_TYPES[$mime], 'local');
        $name = Str::limit(trim((string) preg_replace('/[^\pL\pM\pN ._()-]+/u', '_', pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME))) ?: 'syllabus', 120, '').'.'.self::MIME_TYPES[$mime];
        $old = $syllabus->file_path;
        $syllabus->update(['file_path' => $path, 'file_name' => $name, 'file_mime' => $mime, 'file_size_bytes' => (int) $upload->getSize(), 'version' => $syllabus->version + 1]);
        if ($old !== null) {
            Storage::disk('local')->delete($old);
        }
        $this->audit->record('lesson_plans.file_set', $syllabus, new: ['file' => $name, 'size_bytes' => (int) $upload->getSize()], actor: $actor, organizationId: $company->getKey());

        return $syllabus;
    }

    public function removeFile(Organization $company, Organization $unit, Syllabus $syllabus, User $actor): Syllabus
    {
        $this->mustEdit($company, $unit, $actor, $syllabus->level_id, $syllabus->subject_id);
        if ($syllabus->file_path !== null) {
            Storage::disk('local')->delete($syllabus->file_path);
            $this->audit->record('lesson_plans.file_removed', $syllabus, old: ['file' => $syllabus->file_name], actor: $actor, organizationId: $company->getKey());
            $syllabus->update(['file_path' => null, 'file_name' => null, 'file_mime' => null, 'file_size_bytes' => null, 'version' => $syllabus->version + 1]);
        }

        return $syllabus;
    }

    /** A short signed link to the file (made only after the person's access was checked). */
    public function fileLink(Syllabus $syllabus): ?string
    {
        return $syllabus->file_path === null ? null : URL::temporarySignedRoute('lesson_plans.files.show', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $syllabus->organization_id, 'syllabus' => $syllabus->getKey(),
        ], absolute: false);
    }

    private function mustEdit(Organization $company, Organization $unit, User $actor, string $levelId, string $subjectId): void
    {
        if (! $this->teaching->mayEditSyllabus($company, $unit, $actor, $levelId, $subjectId)) {
            throw LessonPlanException::notYourSubject();
        }
    }

    /** @param  list<string>  $fields */
    private function checkVersion(Syllabus|Lesson|Topic $record, int $baseVersion, array $fields): void
    {
        if ($record->version !== $baseVersion) {
            throw LessonPlanException::versionConflict([...$record->only($fields), 'version' => $record->version]);
        }
    }

    /** Copy lessons and topics (not dates or ticks). @return int Topics copied. */
    private function copy(Organization $company, Syllabus $source, Syllabus $target): int
    {
        $topics = $this->place->query(Topic::class, $company)->where('syllabus_id', $source->getKey())->orderBy('sort_order')->get()->groupBy('lesson_id');
        $count = 0;
        foreach ($this->place->query(Lesson::class, $company)->where('syllabus_id', $source->getKey())->orderBy('sort_order')->get() as $lesson) {
            $copy = $this->place->query(Lesson::class, $company)->create([
                'organization_id' => $company->getKey(), 'syllabus_id' => $target->getKey(), 'title' => $lesson->title, 'note' => $lesson->note, 'sort_order' => $lesson->sort_order,
            ]);
            foreach ($topics[$lesson->getKey()] ?? [] as $topic) {
                $this->place->query(Topic::class, $company)->create([
                    'organization_id' => $company->getKey(), 'syllabus_id' => $target->getKey(), 'lesson_id' => $copy->getKey(),
                    'title' => $topic->title, 'note' => $topic->note, 'periods' => $topic->periods, 'sort_order' => $topic->sort_order,
                ]);
                $count++;
            }
        }

        return $count;
    }

    private function title(string $title): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', $title)), 200, '');
    }

    private function clean(?string $text): ?string
    {
        $text = $text === null ? null : trim($text);

        return $text === '' ? null : $text;
    }
}
