<?php

namespace Modules\Calendar\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Attendance\Directory\StaffHolidays;
use Modules\Education\Directory\AcademicDirectory;
use Modules\EducationExams\Directory\ExamDates;
use Modules\StudentAttendance\Directory\SchoolHolidays;

/**
 * What the calendar can read besides its own events, each only while that
 * module is on for the company: students' holidays (Student attendance),
 * staff days off (Attendance), exam days (Exams) and class names (Education).
 * Never their tables: only their public services.
 */
class Sources
{
    public function __construct(private ModuleResolver $modules) {}

    public function education(Organization $company): bool
    {
        return class_exists(AcademicDirectory::class) && $this->modules->isEnabled('education', $company);
    }

    public function school(Organization $company): bool
    {
        return class_exists(SchoolHolidays::class) && $this->modules->isEnabled('student_attendance', $company);
    }

    public function staff(Organization $company): bool
    {
        return class_exists(StaffHolidays::class) && $this->modules->isEnabled('attendance', $company);
    }

    public function exams(Organization $company): bool
    {
        return class_exists(ExamDates::class) && $this->modules->isEnabled('education_exams', $company);
    }

    /** @return array{school: bool, staff: bool, exams: bool, education: bool} */
    public function available(Organization $company): array
    {
        return ['school' => $this->school($company), 'staff' => $this->staff($company), 'exams' => $this->exams($company), 'education' => $this->education($company)];
    }
}
