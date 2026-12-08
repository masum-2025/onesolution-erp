<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Access\AccessResolver;
use App\Platform\Modules\Services\ModuleToggleService;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Modules\Accounting\Services\Books;
use Modules\Accounting\Services\ChartOfAccounts;
use Modules\Accounting\Services\FiscalCalendar;
use Modules\Education\Models\Student;
use Modules\Education\Services\Education;
use Modules\Education\Services\Presets;
use Modules\Education\Services\Structure;
use Modules\Education\Services\Students;
use Modules\EducationExams\Models\MarkSheet;
use Modules\EducationExams\Services\ExamOffice;
use Modules\EducationExams\Services\Exams;
use Modules\EducationExams\Services\Grading;
use Modules\EducationExams\Services\MarkSheets;
use Modules\EducationExams\Services\Results;
use Modules\EducationFees\Services\Billing;
use Modules\EducationFees\Services\Collections;
use Modules\EducationFees\Services\FeeSetup;
use Modules\Hrm\Services\EmployeeLifecycle;
use Modules\Library\Models\Member;
use Modules\Library\Services\Catalogue;
use Modules\Library\Services\Desk;
use Modules\Library\Services\Members;
use Modules\Library\Services\Place;
use Modules\Notices\Services\Notices;
use Modules\StudentAttendance\Services\Sheets;
use Modules\Timetable\Services\Bells;
use Modules\Timetable\Services\Routines;

/**
 * Local-only demo school data (SHOW-5a-2), in the demo group's "Demo School":
 * six teachers, classes 6 to 8 with 20 students and a guardian each, a weekly
 * routine, two weeks of attendance, two months of fees (paid, part paid and
 * owed), a published exam, notices and a small library. Dates follow the day
 * it runs, in a school year that began four months ago.
 *
 * Everything goes through the modules' own services, as the screens would do
 * it, in one transaction. It only adds: it stops when the school has students.
 * Phone numbers are placeholders (01700-000xxx).
 */
class DemoEducationSeeder extends Seeder
{
    /** Subject code => its teacher (English, Bangla, gender). */
    private const TEACHERS = [
        'BAN1' => ['Salma Khatun', 'সালমা খাতুন', 'female'],
        'ENG1' => ['Rafiqul Islam', 'রফিকুল ইসলাম', 'male'],
        'MATH' => ['Anwar Hossain', 'আনোয়ার হোসেন', 'male'],
        'SCI' => ['Nasrin Sultana', 'নাসরিন সুলতানা', 'female'],
        'BGS' => ['Bimal Chandra Das', 'বিমল চন্দ্র দাস', 'male'],
        'REL' => ['Abdul Matin', 'আব্দুল মতিন', 'male'],
    ];

    /** Level code => monthly tuition (paisa). */
    private const CLASSES = ['C6' => 120000, 'C7' => 130000, 'C8' => 140000];

    private const STUDENTS_PER_CLASS = 20;

    private const GIRLS = [['Ayesha', 'আয়েশা'], ['Fatema', 'ফাতেমা'], ['Nusrat', 'নুসরাত'], ['Sumaiya', 'সুমাইয়া'], ['Tania', 'তানিয়া'], ['Mim', 'মিম'], ['Riya', 'রিয়া'], ['Jannat', 'জান্নাত'], ['Sadia', 'সাদিয়া'], ['Puja', 'পূজা']];

    private const BOYS = [['Rahim', 'রহিম'], ['Karim', 'করিম'], ['Tanvir', 'তানভীর'], ['Sakib', 'সাকিব'], ['Arif', 'আরিফ'], ['Nayeem', 'নাঈম'], ['Imran', 'ইমরান'], ['Rakib', 'রাকিব'], ['Fahim', 'ফাহিম'], ['Joy', 'জয়']];

    private const SURNAMES = [['Ahmed', 'আহমেদ'], ['Hossain', 'হোসেন'], ['Rahman', 'রহমান']];

    private const FATHERS = ['Abul Kalam', 'Jahangir', 'Mizanur', 'Shahidul', 'Delwar', 'Faruk', 'Habibur', 'Monir', 'Nurul', 'Selim'];

    /** Title (English, Bangla), author, copies. */
    private const BOOKS = [
        ['Pather Panchali', 'পথের পাঁচালী', 'Bibhutibhushan Bandyopadhyay', 3],
        ['Gitanjali', 'গীতাঞ্জলি', 'Rabindranath Tagore', 2],
        ['Sanchita', 'সঞ্চিতা', 'Kazi Nazrul Islam', 2],
        ['Sultana\'s Dream', 'সুলতানার স্বপ্ন', 'Begum Rokeya', 3],
        ['Chander Pahar', 'চাঁদের পাহাড়', 'Bibhutibhushan Bandyopadhyay', 2],
        ['Abol Tabol', 'আবোল তাবোল', 'Sukumar Ray', 2],
        ['Treasure Island', 'ট্রেজার আইল্যান্ড', 'R. L. Stevenson', 2],
        ['Around the World in Eighty Days', 'আশি দিনে বিশ্বভ্রমণ', 'Jules Verne', 2],
    ];

    private Organization $company;

    private Organization $campus;

    private User $owner;

    /** The second pair of eyes (checks marks) and the fee counter. */
    private User $accountant;

    private CarbonImmutable $today;

    private Model $session;

    /** @var array<string, string> Subject code => employee id. */
    private array $teachers = [];

    /** @var array<string, string> Subject code => subject id. */
    private array $subjects = [];

    /** @var array<string, array{level: string, section: string, students: list<string>}> By level code. */
    private array $classes = [];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        $company = $group === null ? null : Organization::query()->where('parent_id', $group->id)->where('type', OrganizationType::Company)->where('sector_key', 'school')->orderBy('created_at')->first();
        $campus = $company === null ? null : Organization::query()->where('parent_id', $company->id)->where('type', OrganizationType::Branch)->orderBy('created_at')->first();
        $owner = User::query()->where('email', 'school.owner@demo.test')->first();
        $accountant = User::query()->where('email', 'accountant@demo.test')->first();
        if ($company === null || $campus === null || $owner === null || $accountant === null) {
            $this->command?->warn('Demo school data skipped: run the demo hierarchy, modules and access first.');

            return;
        }
        $education = app(Education::class);
        if ($education->query(Student::class, $company)->exists()) {
            $this->command?->warn('Demo school data skipped: the school has students already.');

            return;
        }
        [$this->company, $this->campus, $this->owner, $this->accountant] = [$company, $campus, $owner, $accountant];
        $this->today = $education->today($company);

        mt_srand(20261209);
        try {
            foreach (app(SectorCatalog::class)->get('school')->modules as $module) {
                app(ModuleToggleService::class)->enable($company, $module, 'Demo data');
            }
            app(ContextResolver::class)->enterOrganization($owner, $company->id);
            $education->transaction($company, function () {
                $this->books();
                $this->staff();
                $this->structure();
                $this->students();
                $this->routine();
                $this->attendance();
                $this->fees();
                $this->exam();
                $this->library();
                $this->notices();
            });
        } finally {
            app(CurrentContext::class)->clear();
            app(AccessResolver::class)->forget();
        }
    }

    /** Books on the school chart, from the fiscal year (July in Bangladesh) the first fees fall in. */
    private function books(): void
    {
        if (app(Books::class)->isSetUp($this->company)) {
            return;
        }
        $first = $this->today->startOfMonth()->subMonth();
        app(ChartOfAccounts::class)->setUp($this->company, 'school', ($first->month >= 7 ? $first->year : $first->year - 1).'-07-01', $this->owner);
        // In July the second month of fees is already in the next fiscal year.
        if ($this->today->month === 7) {
            app(FiscalCalendar::class)->addYear($this->company, null, $this->owner);
        }
    }

    private function staff(): void
    {
        $number = 900;
        foreach (self::TEACHERS as $subject => [$name, $local, $gender]) {
            $this->teachers[$subject] = app(EmployeeLifecycle::class)->hire($this->campus, [
                'full_name' => $name, 'full_name_local' => $local, 'gender' => $gender, 'phone' => '01700-000'.++$number, 'employment_type' => 'permanent',
                'joined_on' => $this->today->subYears(2)->toDateString(),
            ], $this->owner)->getKey();
        }
    }

    private function structure(): void
    {
        app(Presets::class)->apply($this->company, 'bd_school', $this->owner);
        $this->subjects = app(Structure::class)->list($this->company, 'subjects')->pluck('id', 'code')->all();
        $program = $this->program();
        $levels = app(Structure::class)->list($this->company, 'levels', ['program_id' => $program])->pluck('id', 'code');

        // Always in the middle of a school year, whatever day the demo is made.
        $starts = $this->today->startOfMonth()->subMonths(4);
        $ends = $starts->addYear()->subDay();
        $name = $starts->year === $ends->year ? (string) $starts->year : $starts->year.'-'.$ends->format('y');
        $dates = ['starts_on' => $starts->toDateString(), 'ends_on' => $ends->toDateString(), 'status' => 'open'];
        $year = $this->make('years', ['name' => $name, ...$dates]);
        $this->session = $this->make('sessions', ['academic_year_id' => $year->getKey(), 'kind' => 'year', 'sequence' => 1, 'name' => ['en' => $name, 'bn' => self::bangla($name)], ...$dates]);
        $curriculum = $this->make('curricula', ['program_id' => $program, 'name' => $name, 'effective_from_year' => $starts->year, 'status' => 'active']);

        $classTeachers = array_values($this->teachers);
        foreach (array_keys(self::CLASSES) as $index => $code) {
            $section = $this->make('sections', [
                'unit_id' => $this->campus->getKey(), 'session_id' => $this->session->getKey(), 'level_id' => $levels[$code], 'name' => 'A', 'capacity' => 40, 'class_teacher_id' => $classTeachers[$index],
            ]);
            foreach (array_keys(self::TEACHERS) as $order => $subject) {
                $this->make('curriculum_items', ['curriculum_id' => $curriculum->getKey(), 'level_id' => $levels[$code], 'subject_id' => $this->subjects[$subject], 'kind' => 'compulsory', 'sort_order' => $order]);
                $this->make('subject_teachers', ['section_id' => $section->getKey(), 'subject_id' => $this->subjects[$subject], 'teacher_id' => $this->teachers[$subject]]);
            }
            $this->classes[$code] = ['level' => $levels[$code], 'section' => $section->getKey(), 'students' => []];
        }
    }

    private function students(): void
    {
        $program = $this->program();
        $number = 0;
        foreach (array_keys($this->classes) as $class => $code) {
            for ($i = 0; $i < self::STUDENTS_PER_CLASS; $i++) {
                $girl = $i % 2 === 0;
                [$first, $firstBn] = ($girl ? self::GIRLS : self::BOYS)[intdiv($i, 2)];
                [$last, $lastBn] = self::SURNAMES[($i + $class) % count(self::SURNAMES)];
                $this->classes[$code]['students'][] = app(Students::class)->create($this->company, $this->campus->getKey(), [
                    'name' => "{$first} {$last}", 'name_local' => "{$firstBn} {$lastBn}", 'gender' => $girl ? 'female' : 'male', 'program_id' => $program,
                    'date_of_birth' => $this->today->subYears(11 + $class)->subDays(mt_rand(10, 340))->toDateString(), 'admitted_on' => $this->session->starts_on->toDateString(),
                    'guardians' => [['name' => self::FATHERS[($i + $class * 3) % 10].' '.$last, 'relation' => 'father', 'phone' => '01700-'.str_pad((string) ++$number, 6, '0', STR_PAD_LEFT)]],
                    'enrollment' => ['session_id' => $this->session->getKey(), 'level_id' => $this->classes[$code]['level'], 'section_id' => $this->classes[$code]['section']],
                ], $this->owner)->getKey();
            }
        }
    }

    /** Six lessons a day; each class is two subjects further on, so no teacher is in two rooms at once. */
    private function routine(): void
    {
        $periods = [];
        $time = CarbonImmutable::parse('2026-01-01 08:00');
        foreach (range(1, 7) as $number) {
            $break = $number === 4;
            $ends = $time->addMinutes($break ? 20 : 40);
            $lesson = (string) ($number > 4 ? $number - 1 : $number);
            $periods[] = ['number' => $number, 'starts_at' => $time->format('H:i'), 'ends_at' => $ends->format('H:i'), 'is_break' => $break,
                'name' => $break ? ['en' => 'Break', 'bn' => 'বিরতি'] : ['en' => "Period {$lesson}", 'bn' => 'পিরিয়ড '.self::bangla($lesson)]];
            $time = $ends;
        }
        $bells = app(Bells::class)->save($this->company, $this->campus, null, ['name' => ['en' => 'Day shift', 'bn' => 'দিবা শাখা'], 'periods' => $periods], $this->owner);
        $lessons = app(Bells::class)->periods($this->company, [$bells->getKey()])->flatten()->where('is_break', false)->sortBy('number')->values();
        $routines = app(Routines::class);
        $codes = array_keys(self::TEACHERS);
        foreach (array_values($this->classes) as $class => $row) {
            $timetable = $routines->create($this->company, $this->campus, ['section_id' => $row['section'], 'bell_schedule_id' => $bells->getKey()], $this->owner);
            foreach ($routines->workingDays($this->campus) as $day => $name) {
                foreach ($lessons as $index => $period) {
                    $routines->saveSlot($this->company, $timetable, null, ['day' => $name, 'period_id' => $period->getKey(), 'subject_id' => $this->subjects[$codes[($index + $day + $class * 2) % 6]]], $this->owner);
                }
            }
            $timetable->refresh();
            $routines->publish($this->company, $timetable, (int) $timetable->version, $this->owner);
        }
    }

    /** The last two weeks' school days up to today; about nine of ten present. */
    private function attendance(): void
    {
        $working = app(Routines::class)->workingDays($this->campus);
        for ($back = 14; $back >= 0; $back--) {
            $day = $this->today->subDays($back);
            if (! in_array(strtolower($day->format('D')), $working, true)) {
                continue;
            }
            foreach ($this->classes as $row) {
                $marks = array_map(function (string $student) {
                    $luck = mt_rand(1, 100);

                    return ['student_id' => $student, 'status' => match (true) {
                        $luck <= 6 => 'absent', $luck <= 10 => 'late', $luck <= 12 => 'leave', default => 'present',
                    }];
                }, $row['students']);
                app(Sheets::class)->save($this->company, $this->campus, $this->owner, $row['section'], $day, ['marks' => $marks]);
            }
        }
    }

    /** Last month's and this month's tuition: most have paid, some a part, some nothing yet. */
    private function fees(): void
    {
        $setup = app(FeeSetup::class);
        $head = $setup->saveHead($this->company, null, ['code' => 'TUI', 'name' => ['en' => 'Tuition fee', 'bn' => 'বেতন'], 'frequency' => 'monthly', 'income_key' => 'education_fees.tuition_income', 'is_active' => true], $this->owner);
        foreach (self::CLASSES as $code => $amount) {
            $structure = $setup->saveStructure($this->company, null, ['name' => 'Tuition, class '.substr($code, 1), 'session_id' => $this->session->getKey(), 'level_id' => $this->classes[$code]['level'],
                'lines' => [['head_id' => $head->getKey(), 'amount_minor' => $amount]]], $this->owner);
            $setup->setStructureStatus($this->company, $structure, 'active', (int) $structure->version, $this->owner);
        }
        $thisMonth = $this->today->startOfMonth();
        $lastMonth = $thisMonth->subMonth();
        foreach ([$lastMonth, $thisMonth] as $month) {
            $run = app(Billing::class)->createRun($this->company, $this->campus, ['kind' => 'monthly', 'session_id' => $this->session->getKey(), 'period' => $month->format('Y-m'), 'issue_date' => $month->toDateString()], $this->owner)['run'];
            app(Billing::class)->finalizeRun($this->company, $run, (int) $run->version, $this->owner);
        }
        foreach ($this->classes as $code => $row) {
            foreach ($row['students'] as $index => $student) {
                $turn = $index % 10;
                if ($turn === 0) {
                    continue;
                }
                $this->receive($student, $turn === 1 ? intdiv(self::CLASSES[$code], 2) : self::CLASSES[$code], $lastMonth->addDays(1 + $index));
                if ($turn > 4) {
                    $this->receive($student, self::CLASSES[$code], $thisMonth->addDays($index));
                }
            }
        }
    }

    private function receive(string $student, int $amount, CarbonImmutable $on): void
    {
        $mobile = mt_rand(1, 3) === 1;
        app(Collections::class)->collect($this->company, [
            'student_id' => $student, 'unit_id' => $this->campus->getKey(), 'amount_minor' => $amount, 'method' => $mobile ? 'mobile' : 'cash',
            'reference' => $mobile ? 'DEMO'.mt_rand(100000, 999999) : null, 'received_on' => $on->min($this->today)->toDateString(),
        ], $this->accountant);
    }

    /** A term exam of last month, marked, checked by someone else and published. */
    private function exam(): void
    {
        $exams = app(Exams::class);
        $sheets = app(MarkSheets::class);
        $exam = $exams->save($this->company, null, [
            'unit_id' => $this->campus->getKey(), 'session_id' => $this->session->getKey(), 'kind' => 'term', 'name' => ['en' => 'First term exam', 'bn' => 'প্রথম সাময়িক পরীক্ষা'],
            'starts_on' => $this->today->subDays(40)->toDateString(), 'ends_on' => $this->today->subDays(30)->toDateString(),
            'grading_scheme_id' => app(Grading::class)->schemes($this->company)->firstWhere('code', 'bd_school_gpa5')->getKey(),
        ], $this->owner);
        // Each student about as good in every subject; a few fail one.
        $ability = [];
        foreach ($this->classes as $row) {
            $exams->papersFromCurriculum($this->company, $exam, $row['level'], 10000, 3300, $this->owner);
            foreach ($row['students'] as $student) {
                $ability[$student] = mt_rand(42, 88);
            }
        }
        $exam = $exams->setStatus($this->company, $exam, 'marking', (int) $exam->version, $this->owner, $sheets);
        foreach (app(ExamOffice::class)->query(MarkSheet::class, $this->company)->where('exam_id', $exam->getKey())->get() as $sheet) {
            $entries = $sheets->entries($this->company, $sheet);
            $rows = array_map(fn (array $student) => [
                'student_id' => $student['id'], 'part_id' => $entries['parts'][0]->getKey(), 'marks_centi' => 100 * max(20, min(98, $ability[$student['id']] + mt_rand(-14, 12))),
            ], $entries['students']);
            $sheet = $sheets->save($this->company, $sheet, $rows, $this->owner);
            $sheet = $sheets->submit($this->company, $sheet, (int) $sheet->version, $this->owner);
            if ($sheet->status === 'submitted') {
                $sheets->decide($this->company, $sheet, true, null, (int) $sheet->version, $this->accountant);
            }
        }
        $exam = $exams->setStatus($this->company, $exam, 'closed', (int) $exam->version, $this->owner, $sheets);
        app(Results::class)->publishExam($this->company, $exam, (int) $exam->version, $this->owner);
    }

    /** Books on the shelf, class 6 as members, eight books lent (two late). */
    private function library(): void
    {
        foreach (self::BOOKS as [$en, $bn, $author, $copies]) {
            app(Catalogue::class)->saveBook($this->company, $this->campus, null, ['title' => ['en' => $en, 'bn' => $bn], 'authors' => $author, 'language' => 'bn', 'is_active' => true, 'copies' => $copies], $this->owner);
        }
        app(Members::class)->addPeople($this->company, $this->campus, 'student', $this->classes['C6']['students'], $this->owner);
        $cards = app(Place::class)->query(Member::class, $this->company)->orderBy('card_seq')->limit(8)->pluck('card_no');
        foreach ($cards as $index => $card) {
            $on = $this->today->subDays($index < 2 ? 20 : $index);
            app(Desk::class)->issue($this->company, $this->campus, [
                'copy' => str_pad((string) ($index * 2 + 1), 6, '0', STR_PAD_LEFT), 'member' => $card, 'due_on' => $on->addDays(14)->toDateString(),
            ], $this->owner, on: $on->setTime(6, 0));
        }
    }

    /** On the notice board only: nothing goes out by SMS or mail. */
    private function notices(): void
    {
        $notices = app(Notices::class);
        foreach ([
            [['en' => 'First term results are out', 'bn' => 'প্রথম সাময়িক পরীক্ষার ফল প্রকাশ'], ['en' => 'Results of the first term exam are published. Report cards can be collected from the class teacher.', 'bn' => 'প্রথম সাময়িক পরীক্ষার ফল প্রকাশ হয়েছে। শ্রেণি শিক্ষকের কাছ থেকে রিপোর্ট কার্ড সংগ্রহ করুন।']],
            [['en' => 'Guardians\' meeting on Thursday', 'bn' => 'বৃহস্পতিবার অভিভাবক সভা'], ['en' => 'All guardians are invited to the school hall at 10 am on Thursday.', 'bn' => 'বৃহস্পতিবার সকাল ১০টায় স্কুলের হলরুমে সব অভিভাবককে আমন্ত্রণ।']],
            [['en' => 'Monthly fees', 'bn' => 'মাসিক বেতন'], ['en' => 'Please pay this month\'s fee by the 10th.', 'bn' => 'এই মাসের বেতন ১০ তারিখের মধ্যে পরিশোধ করুন।']],
        ] as [$title, $body]) {
            $notice = $notices->save($this->company, $this->campus, null, [
                'title' => $title, 'body' => $body, 'channels' => ['board'], 'show_on_website' => false, 'requires_ack' => false,
                'audience' => ['staff' => [], 'education' => ['session_id' => $this->session->getKey(), 'who' => 'guardians']],
            ], $this->owner);
            $notice = $notices->send($this->company, $this->campus, $notice, (int) $notice->version, $this->owner);
            // Now, not when a queue worker comes by (the queued job then finds it sent).
            $notices->deliver($this->company, $notice->getKey());
        }
    }

    private function program(): string
    {
        return app(Structure::class)->list($this->company, 'programs')->firstWhere('code', 'SEC')->getKey();
    }

    /** @param  array<string, mixed>  $data */
    private function make(string $kind, array $data): Model
    {
        return app(Structure::class)->save($this->company, $kind, null, null, $data, $this->owner);
    }

    private static function bangla(string $text): string
    {
        return strtr($text, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    }
}
