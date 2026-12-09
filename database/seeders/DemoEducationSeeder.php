<?php

namespace Database\Seeders;

use App\Models\User;
use App\Platform\Access\AccessResolver;
use App\Platform\Access\Models\Role;
use App\Platform\Access\Services\RoleService;
use App\Platform\Modules\Services\ModuleToggleService;
use App\Platform\Packaging\Actions\ApplySectorPackage;
use App\Platform\Packaging\SectorCatalog;
use App\Platform\Tenancy\Actions\AddMember;
use App\Platform\Tenancy\Actions\CreateOrganization;
use App\Platform\Tenancy\Context\ContextResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\MembershipType;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Models\Partner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Modules\Accounting\Services\Books;
use Modules\Accounting\Services\ChartOfAccounts;
use Modules\Accounting\Services\FiscalCalendar;
use Modules\Education\Models\Program;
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
use Modules\StudentAttendance\Services\Calendar;
use Modules\StudentAttendance\Services\Sheets;
use Modules\Timetable\Services\Bells;
use Modules\Timetable\Services\Routines;

/**
 * Local-only demo education data (SHOW-5a): the demo group's school, and beside
 * it a college, a university, a madrasa and a coaching centre (PROFILES). Each
 * has teachers, students with a guardian, a weekly routine, two weeks of
 * attendance, two months of fees (paid, part paid and owed), a published exam,
 * notices and a small library. Dates follow the day it runs, always inside a
 * running session.
 *
 * Everything goes through the modules' own services, as the screens would do
 * it, one transaction an institution. It only adds: an institution that has
 * students is left alone. Phone numbers are placeholders (01700-000xxx).
 * Logins (local only): {sector}.owner@ and {sector}.accounts@demo.test,
 * password DemoStockSeeder::PASSWORD (the school's are DemoAccessSeeder's).
 */
class DemoEducationSeeder extends Seeder
{
    /**
     * By sector. classes: [level code, section, monthly fee in paisa]; age: of the first class;
     * starts: the first lesson; exam: its name, kind and pass mark of 100.
     */
    private const PROFILES = [
        'school' => [
            'name' => ['en' => 'Demo School', 'bn' => 'ডেমো স্কুল'], 'preset' => 'bd_school', 'program' => 'SEC',
            'classes' => [['C6', 'A', 120000], ['C7', 'A', 130000], ['C8', 'A', 140000]], 'students' => 20, 'age' => 11,
            'subjects' => ['BAN1', 'ENG1', 'MATH', 'SCI', 'BGS', 'REL'], 'starts' => '08:00',
            'grading' => 'bd_school_gpa5', 'exam' => [['en' => 'First term exam', 'bn' => 'প্রথম সাময়িক পরীক্ষা'], 'term', 33],
        ],
        'college' => [
            'name' => ['en' => 'Demo College', 'bn' => 'ডেমো কলেজ'], 'preset' => 'bd_college', 'program' => 'HSC',
            'classes' => [['XI', 'Science', 200000], ['XII', 'Science', 220000]], 'students' => 12, 'age' => 16,
            'subjects' => ['BAN', 'ENG', 'ICT', 'PHY', 'CHEM', 'HMATH'], 'starts' => '09:00',
            'grading' => 'bd_school_gpa5', 'exam' => [['en' => 'Half-yearly exam', 'bn' => 'অর্ধবার্ষিক পরীক্ষা'], 'term', 33],
        ],
        'university' => [
            'name' => ['en' => 'Demo University', 'bn' => 'ডেমো বিশ্ববিদ্যালয়'], 'preset' => 'university', 'program' => 'BSCSE',
            'classes' => [['S1', 'A', 800000], ['S1', 'B', 800000]], 'students' => 12, 'age' => 18,
            'subjects' => ['CSE101', 'CSE102', 'MAT101', 'ENG101'], 'starts' => '09:00',
            'grading' => 'bd_university_ugc', 'exam' => [['en' => 'Mid-term exam', 'bn' => 'মিডটার্ম পরীক্ষা'], 'term', 40],
        ],
        'madrasa' => [
            'name' => ['en' => 'Demo Madrasa', 'bn' => 'ডেমো মাদ্রাসা'], 'preset' => 'madrasa', 'program' => 'DKL',
            'classes' => [['D1', 'A', 60000], ['D2', 'A', 70000]], 'students' => 12, 'age' => 11,
            'subjects' => ['QUR', 'HAD', 'ARB', 'FIQ', 'BAN', 'MATH'], 'starts' => '08:00',
            'grading' => 'bd_school_gpa5', 'exam' => [['en' => 'First term exam', 'bn' => 'প্রথম সাময়িক পরীক্ষা'], 'term', 33],
        ],
        'coaching' => [
            'name' => ['en' => 'Demo Coaching', 'bn' => 'ডেমো কোচিং'], 'preset' => 'coaching', 'program' => 'SSCPREP',
            'classes' => [['FULL', 'Batch 1', 150000], ['FULL', 'Batch 2', 150000]], 'students' => 12, 'age' => 15,
            'subjects' => ['MATH', 'PHY', 'CHEM', 'ENG'], 'starts' => '16:00',
            'grading' => 'bd_school_gpa5', 'exam' => [['en' => 'Model test 1', 'bn' => 'মডেল টেস্ট ১'], 'test', 33],
        ],
    ];

    /** One for each subject, in order (English, Bangla, gender). */
    private const TEACHERS = [
        ['Salma Khatun', 'সালমা খাতুন', 'female'], ['Rafiqul Islam', 'রফিকুল ইসলাম', 'male'], ['Anwar Hossain', 'আনোয়ার হোসেন', 'male'],
        ['Nasrin Sultana', 'নাসরিন সুলতানা', 'female'], ['Abdul Matin', 'আব্দুল মতিন', 'male'], ['Kamal Uddin', 'কামাল উদ্দিন', 'male'],
    ];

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

    /** @var array<string, mixed> */
    private array $profile;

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

    /** @var list<array{code: string, fee: int, level: string, section: string, students: list<string>}> */
    private array $classes = [];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $group = DemoHierarchySeeder::group(Partner::query()->where('is_house', true)->first());
        if ($group === null) {
            $this->command?->warn('Demo education data skipped: run the demo hierarchy first.');

            return;
        }
        foreach (self::PROFILES as $sector => $profile) {
            $this->institution($group, $sector, $profile);
        }
    }

    /** @param  array<string, mixed>  $profile */
    private function institution(Organization $group, string $sector, array $profile): void
    {
        $company = Organization::query()->where('parent_id', $group->id)->where('type', OrganizationType::Company)->where('sector_key', $sector)->orderBy('created_at')->get()
            ->first(fn (Organization $company) => $company->displayName('en') === $profile['name']['en']);
        $education = app(Education::class);
        if ($company !== null && $education->query(Student::class, $company)->exists()) {
            $this->command?->warn("{$profile['name']['en']} skipped: it has students already.");

            return;
        }
        $company ??= $sector === 'school' ? null : app(CreateOrganization::class)->handle(OrganizationType::Company, ['name' => $profile['name'], 'sector_key' => $sector], parent: $group);
        $campus = $company === null ? null : (Organization::query()->where('parent_id', $company->id)->where('type', OrganizationType::Branch)->orderBy('created_at')->first()
            ?? app(CreateOrganization::class)->handle(OrganizationType::Branch, ['name' => ['en' => 'Main Campus', 'bn' => 'প্রধান ক্যাম্পাস']], parent: $company));
        if ($company === null) {
            $this->command?->warn('Demo School skipped: run the demo hierarchy first.');

            return;
        }
        [$this->profile, $this->company, $this->campus, $this->today] = [$profile, $company, $campus, $education->today($company)];
        [$this->teachers, $this->subjects, $this->classes] = [[], [], []];

        mt_srand(20261209);
        try {
            // The website module first: the package sets its look for the sector only where it is on.
            foreach (['education', 'edu_website'] as $module) {
                app(ModuleToggleService::class)->enable($company, $module, 'Demo data');
            }
            app(ApplySectorPackage::class)->handle($company->fresh());
            foreach (app(SectorCatalog::class)->get($sector)->modules as $module) {
                app(ModuleToggleService::class)->enable($company, $module, 'Demo data');
            }
            $this->people($sector);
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

    /** The owner, who sets everything up, and an accountant. */
    private function people(string $sector): void
    {
        $this->owner = $this->person(ucfirst($sector).' Owner', "{$sector}.owner@demo.test", MembershipType::Owner);
        app(ContextResolver::class)->enterOrganization($this->owner, $this->company->id);
        $this->accountant = $this->person('Demo Accountant', $sector === 'school' ? 'accountant@demo.test' : "{$sector}.accounts@demo.test", MembershipType::Staff);
        $membership = $this->company->memberships()->where('user_id', $this->accountant->id)->sole();
        $role = Role::query()->where('organization_id', $this->company->id)->where('template_key', 'accountant')->first();
        if ($sector !== 'school' && $role !== null) {
            app(RoleService::class)->syncMembershipRoles($membership, [$role->id], $this->owner, 'Demo data');
        }
    }

    private function person(string $name, string $email, MembershipType $type): User
    {
        $person = User::query()->where('email', $email)->first()
            ?? User::query()->forceCreate(['name' => $name, 'email' => $email, 'password' => DemoStockSeeder::PASSWORD, 'email_verified_at' => now()]);
        if (! $this->company->memberships()->where('user_id', $person->id)->exists()) {
            app(AddMember::class)->handle($this->company, $person, $type);
        }

        return $person;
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
        foreach ($this->profile['subjects'] as $index => $subject) {
            [$name, $local, $gender] = self::TEACHERS[$index];
            $this->teachers[$subject] = app(EmployeeLifecycle::class)->hire($this->campus, [
                'full_name' => $name, 'full_name_local' => $local, 'gender' => $gender, 'phone' => '01700-000'.++$number, 'employment_type' => 'permanent',
                'joined_on' => $this->today->subYears(2)->toDateString(),
            ], $this->owner)->getKey();
        }
    }

    private function structure(): void
    {
        app(Presets::class)->apply($this->company, $this->profile['preset'], $this->owner);
        $this->subjects = app(Structure::class)->list($this->company, 'subjects')->pluck('id', 'code')->all();
        $program = $this->program();
        $kind = $program->progression;
        $program = $program->getKey();
        $levels = app(Structure::class)->list($this->company, 'levels', ['program_id' => $program])->pluck('id', 'code');

        // Always inside a running session, whatever day the demo is made: a school year that
        // began four months ago, or a semester or term of six months that began two months ago.
        $starts = $this->today->startOfMonth()->subMonths($kind === 'year' ? 4 : 2);
        $ends = $starts->addYear()->subDay();
        $name = $starts->year === $ends->year ? (string) $starts->year : $starts->year.'-'.$ends->format('y');
        $bn = self::bangla($name);
        $year = $this->make('years', ['name' => $name, 'starts_on' => $starts->toDateString(), 'ends_on' => $ends->toDateString(), 'status' => 'open']);
        $this->session = $this->make('sessions', [
            'academic_year_id' => $year->getKey(), 'kind' => $kind, 'sequence' => 1, 'status' => 'open', 'starts_on' => $starts->toDateString(),
            'ends_on' => ($kind === 'year' ? $ends : $starts->addMonths(6)->subDay())->toDateString(),
            'name' => match ($kind) {
                'year' => ['en' => $name, 'bn' => $bn],
                'semester' => ['en' => "Semester 1, {$name}", 'bn' => "সেমিস্টার ১, {$bn}"],
                default => ['en' => "Term 1, {$name}", 'bn' => "টার্ম ১, {$bn}"],
            },
        ]);
        $curriculum = $this->make('curricula', ['program_id' => $program, 'name' => $name, 'effective_from_year' => $starts->year, 'status' => 'active']);

        $classTeachers = array_values($this->teachers);
        foreach ($this->profile['classes'] as $index => [$code, $name, $fee]) {
            $section = $this->make('sections', [
                'unit_id' => $this->campus->getKey(), 'session_id' => $this->session->getKey(), 'level_id' => $levels[$code], 'name' => $name, 'capacity' => 40, 'class_teacher_id' => $classTeachers[$index],
            ]);
            $newLevel = ! in_array($code, array_column($this->classes, 'code'), true);
            foreach ($this->profile['subjects'] as $order => $subject) {
                if ($newLevel) {
                    $this->make('curriculum_items', ['curriculum_id' => $curriculum->getKey(), 'level_id' => $levels[$code], 'subject_id' => $this->subjects[$subject], 'kind' => 'compulsory', 'sort_order' => $order]);
                }
                $this->make('subject_teachers', ['section_id' => $section->getKey(), 'subject_id' => $this->subjects[$subject], 'teacher_id' => $this->teachers[$subject]]);
            }
            $this->classes[] = ['code' => $code, 'fee' => $fee, 'level' => $levels[$code], 'section' => $section->getKey(), 'students' => []];
        }
    }

    private function students(): void
    {
        $program = $this->program()->getKey();
        $number = 0;
        foreach ($this->classes as $class => $row) {
            for ($i = 0; $i < $this->profile['students']; $i++) {
                $girl = $i % 2 === 0;
                [$first, $firstBn] = ($girl ? self::GIRLS : self::BOYS)[intdiv($i, 2)];
                [$last, $lastBn] = self::SURNAMES[($i + $class) % count(self::SURNAMES)];
                $this->classes[$class]['students'][] = app(Students::class)->create($this->company, $this->campus->getKey(), [
                    'name' => "{$first} {$last}", 'name_local' => "{$firstBn} {$lastBn}", 'gender' => $girl ? 'female' : 'male', 'program_id' => $program,
                    'date_of_birth' => $this->today->subYears($this->profile['age'] + $class)->subDays(mt_rand(10, 340))->toDateString(), 'admitted_on' => $this->session->starts_on->toDateString(),
                    'guardians' => [['name' => self::FATHERS[($i + $class * 3) % 10].' '.$last, 'relation' => 'father', 'phone' => '01700-'.str_pad((string) ++$number, 6, '0', STR_PAD_LEFT)]],
                    'enrollment' => ['session_id' => $this->session->getKey(), 'level_id' => $row['level'], 'section_id' => $row['section']],
                ], $this->owner)->getKey();
            }
        }
    }

    /** Every subject once a day; each class starts some subjects further on, so no teacher is in two rooms at once. */
    private function subjectAt(int $class, int $day, int $lesson): string
    {
        $subjects = $this->profile['subjects'];

        return $this->subjects[$subjects[($lesson + $day + $class * intdiv(count($subjects), count($this->classes))) % count($subjects)]];
    }

    private function routine(): void
    {
        $periods = [];
        $time = CarbonImmutable::parse('2026-01-01 '.$this->profile['starts']);
        foreach (range(1, count($this->profile['subjects']) + 1) as $number) {
            $break = $number === 4;
            $ends = $time->addMinutes($break ? 20 : 40);
            $lesson = (string) ($number > 4 ? $number - 1 : $number);
            $periods[] = ['number' => $number, 'starts_at' => $time->format('H:i'), 'ends_at' => $ends->format('H:i'), 'is_break' => $break,
                'name' => $break ? ['en' => 'Break', 'bn' => 'বিরতি'] : ['en' => "Period {$lesson}", 'bn' => 'পিরিয়ড '.self::bangla($lesson)]];
            $time = $ends;
        }
        $bells = app(Bells::class)->save($this->company, $this->campus, null, ['name' => ['en' => 'Daily bells', 'bn' => 'প্রতিদিনের সময়সূচি'], 'periods' => $periods], $this->owner);
        $lessons = app(Bells::class)->periods($this->company, [$bells->getKey()])->flatten()->where('is_break', false)->sortBy('number')->values();
        $routines = app(Routines::class);
        foreach ($this->classes as $class => $row) {
            $timetable = $routines->create($this->company, $this->campus, ['section_id' => $row['section'], 'bell_schedule_id' => $bells->getKey()], $this->owner);
            foreach ($routines->workingDays($this->campus) as $day => $name) {
                foreach ($lessons as $index => $period) {
                    $routines->saveSlot($this->company, $timetable, null, ['day' => $name, 'period_id' => $period->getKey(), 'subject_id' => $this->subjectAt($class, $day, $index)], $this->owner);
                }
            }
            $timetable->refresh();
            $routines->publish($this->company, $timetable, (int) $timetable->version, $this->owner);
        }
    }

    /** The last two weeks' school days up to today; about nine of ten present. By lesson where the rule says so (a university). */
    private function attendance(): void
    {
        $sheets = app(Sheets::class);
        $slots = [null];
        if ($sheets->byPeriod($this->company, $this->campus->getKey())) {
            $slots = array_map(fn (int $number) => app(Calendar::class)->savePeriod($this->company, null, [
                'unit_id' => $this->campus->getKey(), 'number' => $number, 'name' => ['en' => "Period {$number}", 'bn' => 'পিরিয়ড '.self::bangla((string) $number)],
            ], $this->owner)->getKey(), range(1, count($this->profile['subjects'])));
        }
        $working = app(Routines::class)->workingDays($this->campus);
        for ($back = 14; $back >= 0; $back--) {
            $day = $this->today->subDays($back);
            $weekday = array_search(strtolower($day->format('D')), $working, true);
            if ($weekday === false) {
                continue;
            }
            foreach ($this->classes as $class => $row) {
                foreach ($slots as $lesson => $slot) {
                    $marks = array_map(function (string $student) {
                        $luck = mt_rand(1, 100);

                        return ['student_id' => $student, 'status' => match (true) {
                            $luck <= 6 => 'absent', $luck <= 10 => 'late', $luck <= 12 => 'leave', default => 'present',
                        }];
                    }, $row['students']);
                    $sheets->save($this->company, $this->campus, $this->owner, $row['section'], $day, [
                        'marks' => $marks, ...($slot === null ? [] : ['period_id' => $slot, 'subject_id' => $this->subjectAt($class, $weekday, $lesson)]),
                    ]);
                }
            }
        }
    }

    /** Last month's and this month's tuition: most have paid, some a part, some nothing yet. */
    private function fees(): void
    {
        $setup = app(FeeSetup::class);
        $head = $setup->saveHead($this->company, null, ['code' => 'TUI', 'name' => ['en' => 'Tuition fee', 'bn' => 'বেতন'], 'frequency' => 'monthly', 'income_key' => 'education_fees.tuition_income', 'is_active' => true], $this->owner);
        foreach (collect($this->classes)->unique('code') as $row) {
            $structure = $setup->saveStructure($this->company, null, ['name' => 'Tuition '.$row['code'], 'session_id' => $this->session->getKey(), 'level_id' => $row['level'],
                'lines' => [['head_id' => $head->getKey(), 'amount_minor' => $row['fee']]]], $this->owner);
            $setup->setStructureStatus($this->company, $structure, 'active', (int) $structure->version, $this->owner);
        }
        $thisMonth = $this->today->startOfMonth();
        $lastMonth = $thisMonth->subMonth();
        foreach ([$lastMonth, $thisMonth] as $month) {
            $run = app(Billing::class)->createRun($this->company, $this->campus, ['kind' => 'monthly', 'session_id' => $this->session->getKey(), 'period' => $month->format('Y-m'), 'issue_date' => $month->toDateString()], $this->owner)['run'];
            app(Billing::class)->finalizeRun($this->company, $run, (int) $run->version, $this->owner);
        }
        foreach ($this->classes as $row) {
            foreach ($row['students'] as $index => $student) {
                $turn = $index % 10;
                if ($turn === 0) {
                    continue;
                }
                $this->receive($student, $turn === 1 ? intdiv($row['fee'], 2) : $row['fee'], $lastMonth->addDays(1 + $index));
                if ($turn > 4) {
                    $this->receive($student, $row['fee'], $thisMonth->addDays($index));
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
        [$name, $kind, $pass] = $this->profile['exam'];
        $exam = $exams->save($this->company, null, [
            'unit_id' => $this->campus->getKey(), 'session_id' => $this->session->getKey(), 'kind' => $kind, 'name' => $name,
            'starts_on' => $this->today->subDays(40)->toDateString(), 'ends_on' => $this->today->subDays(30)->toDateString(),
            'grading_scheme_id' => app(Grading::class)->schemes($this->company)->firstWhere('code', $this->profile['grading'])->getKey(),
        ], $this->owner);
        // Each student about as good in every subject; a few fail one.
        $ability = [];
        foreach ($this->classes as $row) {
            $exams->papersFromCurriculum($this->company, $exam, $row['level'], 10000, $pass * 100, $this->owner);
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

    /** Books on the shelf, the first class as members, eight books lent (two late). */
    private function library(): void
    {
        foreach (self::BOOKS as [$en, $bn, $author, $copies]) {
            app(Catalogue::class)->saveBook($this->company, $this->campus, null, ['title' => ['en' => $en, 'bn' => $bn], 'authors' => $author, 'language' => 'bn', 'is_active' => true, 'copies' => $copies], $this->owner);
        }
        app(Members::class)->addPeople($this->company, $this->campus, 'student', $this->classes[0]['students'], $this->owner);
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
        $exam = $this->profile['exam'][0];
        foreach ([
            [['en' => "{$exam['en']}: results are out", 'bn' => "{$exam['bn']}: ফল প্রকাশ"], ['en' => 'Results are published. Report cards can be collected from the office.', 'bn' => 'ফল প্রকাশ হয়েছে। অফিস থেকে রিপোর্ট কার্ড সংগ্রহ করুন।']],
            [['en' => 'Guardians\' meeting on Thursday', 'bn' => 'বৃহস্পতিবার অভিভাবক সভা'], ['en' => 'All guardians are invited to the main hall at 10 am on Thursday.', 'bn' => 'বৃহস্পতিবার সকাল ১০টায় প্রতিষ্ঠানের হলরুমে সব অভিভাবককে আমন্ত্রণ।']],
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

    private function program(): Program
    {
        return app(Structure::class)->list($this->company, 'programs')->firstWhere('code', $this->profile['program']);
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
