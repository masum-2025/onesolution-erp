<?php

namespace Modules\EducationExams\Services;

use App\Models\User;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Education\Directory\DocumentDesk;
use Modules\EducationExams\Exceptions\ExamException;
use Modules\EducationExams\Models\Exam;
use Modules\EducationExams\Models\Paper;
use Modules\EducationExams\Models\PaperRoom;
use Modules\EducationFees\Directory\FeeDirectory;

/**
 * Admit cards (EDU-4a), issued for a section from an Education design of
 * kind admit_card (Education keeps designs, numbers, the QR check and
 * printing; DocumentDesk). This module gives what only it knows: the exam,
 * its dates and the student's routine, one paper a line with its room.
 *
 * - One valid card per student and exam: printing a section again gives
 *   the same cards; a new card replaces the old only when asked.
 * - With rule education_exams.admit_card_requires_clear_dues and fees on,
 *   a student who owes fees gets no card; they are named back as held.
 */
class AdmitCards
{
    public const KIND = 'admit_card';

    private const BANGLA_DIGITS = ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯'];

    public function __construct(
        private ExamOffice $office,
        private AcademicDirectory $academic,
        private ExamRoutine $routine,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private ModuleResolver $modules,
    ) {}

    /** @return list<array<string, mixed>> Active admit card designs. */
    public function designs(Organization $company): array
    {
        return app(DocumentDesk::class)->designs($company, self::KIND);
    }

    /**
     * Issues the cards of a section (or some of its students).
     *
     * @param  list<string>|null  $studentIds
     * @return array{issued: list<array<string, mixed>>, held: list<array{student_id: string, name: string}>}
     */
    public function issue(Organization $company, Organization $unit, Exam $exam, string $templateId, string $sectionId, ?array $studentIds, bool $replace, ?string $opId, User $actor): array
    {
        $design = collect($this->designs($company))->firstWhere('id', $templateId) ?? throw ExamException::notFound('design');
        $section = $this->academic->section($company, $sectionId);
        if ($section === null || $section['session_id'] !== $exam->session_id || ! in_array($section['unit_id'], $this->office->subtreeIds($unit), true)) {
            throw ExamException::notFound('section');
        }
        $students = collect($this->academic->sectionStudents($company, $sectionId))->keyBy('id');
        if ($studentIds !== null) {
            if (array_diff($studentIds, $students->keys()->all()) !== []) {
                throw ExamException::studentNotInSection();
            }
            $students = $students->only($studentIds);
        }
        $papers = $this->office->query(Paper::class, $company)->where('exam_id', $exam->getKey())->where('level_id', $section['level_id'])->whereNotNull('sits_on')
            ->orderBy('sits_on')->orderBy('starts_at')->get();
        if ($papers->isEmpty()) {
            throw ExamException::routineNotSet();
        }

        $held = $this->owing($company, $unit, $students->keys()->all());
        $issue = $students->except($held)->keys()->values()->all();
        $context = $this->context($company, $exam, $papers, $sectionId, (string) $design['locale']);
        $issued = $issue === [] ? [] : app(DocumentDesk::class)->issue(
            $company, $unit, self::KIND, $templateId, $issue, array_fill_keys($issue, $context), "exam:{$exam->getKey()}", $replace, $opId, $actor,
        );

        return [
            'issued' => $issued,
            'held' => array_values(array_map(fn (string $id) => ['student_id' => $id, 'name' => (string) $students[$id]['name']], $held)),
        ];
    }

    /**
     * A family's admit cards (portal): valid cards of exams not over yet,
     * ready to print; none while held for fees owed (rule above).
     *
     * @return array{held: bool, cards: list<array<string, mixed>>}
     */
    public function forStudent(Organization $company, Organization $unit, string $studentId, string $host): array
    {
        if ($this->owing($company, $unit, [$studentId]) !== []) {
            return ['held' => true, 'cards' => []];
        }
        $today = $this->office->today($company)->toDateString();
        $exams = $this->office->query(Exam::class, $company)->whereIn('status', ['draft', 'marking'])
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->limit(50)->get()->keyBy(fn (Exam $exam) => "exam:{$exam->getKey()}");
        $cards = app(DocumentDesk::class)->printable($company, $studentId, self::KIND, $exams->keys()->all(), $host);

        return ['held' => false, 'cards' => array_map(fn (array $card) => [...$card, 'exam' => ['id' => $exams[$card['ref']]->getKey(), 'name' => $exams[$card['ref']]->texts('name')]], $cards)];
    }

    /**
     * Students who owe fees, when the rule asks for clear dues and fees are on.
     *
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    private function owing(Organization $company, Organization $unit, array $studentIds): array
    {
        if ($studentIds === [] || ! $this->rules->get('education_exams.admit_card_requires_clear_dues', $this->contexts->forOrganization($unit))) {
            return [];
        }
        if (! class_exists(FeeDirectory::class) || ! $this->modules->isEnabled('education_fees', $company)) {
            return [];
        }

        return array_values(array_intersect($studentIds, array_keys(app(FeeDirectory::class)->owing($company, $studentIds))));
    }

    /**
     * The exam's values for a design (KIND_PLACEHOLDERS of admit_card), in the design's language.
     *
     * @param  iterable<Paper>  $papers
     * @return array<string, string>
     */
    private function context(Organization $company, Exam $exam, iterable $papers, string $sectionId, string $locale): array
    {
        $papers = collect($papers);
        $subjects = $this->academic->subjects($company, $papers->pluck('subject_id')->unique()->values()->all());
        $rooms = $this->routine->roomsOf($company, $papers->pluck('id')->all())
            ->filter(fn (PaperRoom $room) => $room->section_id === null || $room->section_id === $sectionId)
            ->sortBy(fn (PaperRoom $room) => $room->section_id === null ? 1 : 0)->groupBy('paper_id');
        $session = $this->academic->session($company, $exam->session_id);
        $text = fn (array $names) => (string) ($names[$locale] ?? $names['en'] ?? reset($names) ?: '');

        $lines = $papers->map(function (Paper $paper) use ($subjects, $rooms, $locale, $text) {
            $subject = $subjects[$paper->subject_id] ?? null;
            $room = collect($rooms[$paper->getKey()] ?? [])->first()?->room_name ?? $paper->room;

            return implode(' · ', array_filter([
                $this->day($paper->sits_on, $locale).($paper->starts_at === null ? '' : ' '.$this->digits($paper->starts_at, $locale)),
                $text((array) ($subject['name'] ?? [])) ?: (string) ($subject['code'] ?? ''),
                $room === null || $room === '' ? null : $room,
            ]));
        });

        return [
            'exam.name' => $exam->textIn('name', $locale),
            'exam.session' => $text((array) ($session['name'] ?? [])),
            'exam.dates' => implode(' – ', array_filter([$this->day($exam->starts_on, $locale), $this->day($exam->ends_on, $locale)])),
            'exam.routine' => $lines->implode("\n"),
        ];
    }

    private function day(mixed $date, string $locale): string
    {
        return $date === null ? '' : $this->digits(CarbonImmutable::parse($date)->format('d/m/Y'), $locale);
    }

    private function digits(string $text, string $locale): string
    {
        return $locale === 'bn' ? strtr($text, self::BANGLA_DIGITS) : $text;
    }
}
