# Education: everything UERP has, in One Solutions style (EDU)

Drafted 2026-11-13 for the owner's review. Source: the UERP study in
`C:\laragon\www\uerp-hishabe\` (one file per UERP module, with screens, fields, rules and a
build prompt). **Each step runs in its own new session.** Start a session by reading this
file and the UERP file named in the step. Show the step's plan, wait for "go", then build,
test, commit and merge. Push only when the owner asks.

## How we decide what to copy

- **Take from UERP** what a Bangladeshi school already knows and likes: the words, the
  screen order, and the checks that stop mistakes (for example, the routine refuses a teacher
  in two rooms at the same time).
- **Do it our way** wherever UERP is weak, which is most of the plumbing. That means one
  identity with many memberships, no school or class picker before every list (the page
  remembers the last choice), integer money, ULIDs, events instead of shared tables, rules
  instead of fixed numbers, a portal for parents and students, offline-safe writes, and
  audit logs.
- **Never copy**: UERP's MD5 API passwords, decimal money, raw MySQL SQL (DENSE_RANK),
  comma-separated id columns, or "one invoices table for everything".
- **Every new step also meets the Easy Bangla standard** (`docs/plans/easy-bangla.md`):
  - plain Bangla menu and form words,
  - a "How to" guide on every page,
  - the module's rules on its own settings page,
  - loading, empty and error texts,
  - Bangla digits and the 01XXXXXXXXX mobile number format accepted.
- **Sectors**: school, madrasa, college, university and coaching all use the same modules.
  Words differ through `sector_labels` (class/শ্রেণি, semester, batch). A feature that does
  not fit a sector is switched off per sector in the manifest, never by an `if`.

## EDU-0: Education menu like UERP, but better (do first)

**Today** each education module is its own top-level entry, ordered by module: Education,
Student attendance, Course registration, Fees, Exams, Lectures, Teacher feedback and
Website. As the new modules arrive, this would grow to about 20 top-level entries.

**Proposal**: group the menu by the job people do, in the order of a school day. Daily work
comes first, rare work comes next, and settings come last.

| # | Menu (bn / en) | Items (✓ = exists today, **new** = built in a later step) |
|---|---|---|
| 1 | আজকের কাজ / Today | ✓ overview with attention list (dues, absentees, pending approvals) |
| 2 | ভর্তি / Admission | **new** online applications · ✓ admissions · ✓ enquiries (website) |
| 3 | ছাত্র-ছাত্রী / Students | ✓ student list · ✓ promotion · ✓ certificates, TC and ID cards |
| 4 | ক্লাস ও রুটিন / Classes and routine | ✓ classes and sections · **new** class routine · **new** syllabus · **new** lesson plan · ✓ course registration (university) |
| 5 | হাজিরা / Attendance | ✓ today · ✓ register · ✓ holidays · ✓ periods |
| 6 | পাঠ ও বাড়ির কাজ / Lessons and homework | ✓ lectures and materials · **new** homework · **new** live classes |
| 7 | পরীক্ষা ও ফলাফল / Exams and results | ✓ my mark sheets · ✓ exams · **new** exam routine · **new** admit cards · **new** exam attendance · ✓ results · ✓ corrections · **new** online exam |
| 8 | ফি আদায় / Fees | ✓ counter · ✓ dues · ✓ bills · ✓ takings · ✓ approvals · ✓ bill runs · **new** scholarships |
| 9 | নোটিশ ও যোগাযোগ / Notices | **new** notices · **new** messages and SMS · **new** calendar · **new** complaints |
| 10 | লাইব্রেরি / Library | **new** |
| 11 | পরিবহন / Transport | **new** |
| 12 | হোস্টেল / Hostel | **new** |
| 13 | অফিস ডেস্ক / Front desk | **new** visitors · phone calls · post |
| 14 | শিক্ষক মূল্যায়ন / Teacher feedback | ✓ |
| 15 | ওয়েবসাইট / Website | ✓ |
| 16 | রিপোর্ট / Reports | **new** one page listing every education report |
| — | সেটিংস / Settings | structure, fields, designs, grading, fee heads, the rules of each module |

The rest of the menu stays outside the Education group, in its own section, because these
modules are shared with every sector:

- HR, payroll and leave, shown to schools as "শিক্ষক ও কর্মী" through `sector_labels`.
- Accounting.
- Inventory.
- Fleet.

**Technology**:
- Add a platform menu feature, **menu groups**. Education declares the groups, each with a
  key, a label and an order. Any module can then put its children into a group with
  `'group' => 'education.exams'`.
- A group shows only when at least one of its children is visible. Each child still obeys
  its own module's on/off switch, permission, sector and plan. Turning a module off hides
  only its children.
- `MenuController` and the sidebar learn groups. Modules without a group keep working
  exactly as today.
- Tests:
  - an empty group is hidden,
  - a disabled module's children are hidden,
  - children respect their permissions,
  - partner and tenant isolation is unchanged.

**Open question for the owner**: is the order above right, and should a role-based "My
day" (teacher: routine, attendance, mark sheets, homework) replace "Today" for teachers?

## Build order

Each step is about one session. A step marked a/b is split into a backend session and a
screens session.

| Step | Module (key) | UERP file |
|---|---|---|
| EDU-0 ✓ | Menu groups and the new Education menu (**done** 2026-11-13). Fix: a module that serves many sectors joins a group only where the company's sector fits the group and the owner module is on; elsewhere it keeps its own entry | — |
| EDU-0b | Gap review of the modules we already have | all files |
| EDU-1a/b | Class routine (`timetable`). 1a backend + 1b screens **done** 2026-11-13 (own bell times per campus and shift; attendance by routine period and substitutes later) | academic.md |
| EDU-2a/b | Notices, messages and SMS (`notices`). 2a backend **done** 2026-11-13 (any sector; SMS wallet and staff mailbox later); 2b screens **done** 2026-11-13 | communication.md |
| EDU-3a/b | Online admission (in `education`, with EduWebsite). 3a backend + public pages **done** 2026-11-13 (fee per round, SMS code by rule, off by default); 3b office screens **done** 2026-11-14 (rounds page, merit list, files, website apply button) | other.md |
| EDU-4a/b | Exam routine, admit cards, exam attendance (in `education_exams`). 4a backend **done** 2026-11-14 (rooms + invigilators with clash checks, attendance offline-safe, admit cards as an Education design kind `admit_card`); 4b screens **done** 2026-11-14 (routine page, rooms dialog, invigilation, phone attendance offline, admit cards print, portal admit cards) | exam.md |
| EDU-5a/b | Homework and live classes (in `education_lectures`) | academic.md |
| ~~EDU-6~~ | Student ID cards: **already built** (Education documents: designs, QR check, `education.id_card_valid_months`). Any gap goes to EDU-0b | — |
| EDU-7a/b | Student transport (`student_transport`) | library.md |
| EDU-8a/b | Library (`library`). 8a backend and 8b screens **done** 2026-11-17 (any sector; numbered copies with own register numbers and barcodes, students/staff/other members, desk by scan and offline, fines on the fee bill through Fees' new `FeeCharges`, e-books now as the owner asked, late reminders) | library.md |
| EDU-9 | Hostel (`hostel`) | library.md |
| EDU-10 | Calendar: events and holidays (`calendar`) | communication.md |
| EDU-11 | Complaints and front desk (`front_desk`) | communication.md |
| EDU-12 | Syllabus and lesson plan (`lesson_plan`) | academic.md, lessonplan.md |
| EDU-13a/b | Online exam (`online_exam`). 13a backend + 13b screens **done** 2026-11-14 (own module; question bank, timed tests in the portal, auto-marking, short answers by a teacher, marks to an exam part via Exams' `MarkEntry`; shared Education's `PortalStudents`) | onlineexam.md |
| EDU-14a/b | Scholarships (in `education_fees`). 14a backend **done** 2026-11-18 (donors, append-only donor funds, schemes "discount" (approved award → concession) or "fund" (each bill paid its share by a receipt of method `fund`, never more than the fund holds; a void gives it back), awards with maker-checker (rule `scholarship_needs_approval`), pay at issue (rule `scholarship_pays_on_issue`), stipends by a second person, books via account 2170, portal list, donor report); 14b screens **done** 2026-11-18 (scholarships list and page with class-by-class student picking, donors and donor statement, donor report, approvals rows, approvals bell, portal card, menu and reports entries) | accounting.md |
| EDU-15a/b | Fixed assets (`fixed_assets`, every sector). 15a backend **done** 2026-11-18 (own module; register with QR tags, hand-over/return offline too, moves, repairs, monthly depreciation, disposal by two people, postings via Accounting's Ledger, student portal); 15b screens **done** 2026-11-18 (register with QR scan, asset page, who holds what, depreciation, disposals, report, categories, tag sheet, portal) | inventory.md |
| EDU-16a/b | Education reports page, merit list, recognition (awards). 16a backend **done** 2026-11-18 (manifest `reports` + `GET /api/reports` for every module; day book, students by class and gender, yearly student and staff attendance; merit rank already in Exams; new module `recognition`: kinds, awards to one or a team, cash approval by a second person, wall of fame with consent, portal); 16b screens **done** 2026-11-18 (/reports page, day book tab, students by class, yearly student and staff attendance, awards, kinds, portal "My awards", website "Our pride" block). Leftovers: award certificate in Education's designer, Payroll pay-out of cash awards, a reports link outside Education's menu | other.md |

## The steps

### EDU-1 Class routine (`timetable`)
- **Who**: the office or academic head makes the routine. Teachers, students and parents
  view it.
- **Take from UERP**:
  - the weekly grid for each section,
  - the three clash checks: the same subject twice in a slot, a teacher in two places, and a
    room booked twice.
- **Better**:
  - each campus and shift has its own bell schedule,
  - a teacher's own weekly routine is generated from the section routines,
  - print one A4 page for each section and each teacher,
  - split groups (for example practical group A and group B) with a label,
  - clash checks run while the user drags a period, not only on save.
- **Data**: `tt_bell_schedules`, `tt_periods`, `tt_rooms`, `tt_timetables`, `tt_slots`.
- **Rules**: `timetable.max_periods_per_teacher_day`, `timetable.allow_room_double_booking`.
- **Portal**: "আজকের ক্লাস" (today's classes) for students and parents.
- **Later (TT-3)**: substitute teachers.
- **Links**: Student attendance can take attendance for each routine period.

### EDU-2 Notices, messages and SMS (`notices`)
- **Who**: the office and the head send. Teachers send to their own sections. Parents and
  students read in the portal.
- **Take from UERP**:
  - send to one person, a whole role, or a class or section,
  - keep the list of who it was sent to,
  - "Show on website".
- **Better**:
  - one notice can go out as a portal notice, SMS and email together,
  - read receipts,
  - templates with fields (`{student_name}`, `{due_amount}`),
  - an SMS cost estimate before sending, and a wallet balance check,
  - Bangla SMS character counting,
  - scheduled sending, through a queued job.
- **Gateway**: the SMS gateway is the platform's messaging setting. A gateway that is not
  set up gives a clear error that says where to set it.
- **Links**: other modules ask Notices to send through its public service. This covers fee
  dues, absence alerts and results. "Show on website" publishes to EduWebsite by event.
- **Rules**: `notices.sms_daily_limit`, `notices.quiet_hours`.

### EDU-3 Online admission
- **Who**: a guardian applies on the website. The office reviews and admits.
- **Take from UERP**: a public form that becomes a student after approval.
- **Better**:
  - the form fields come from Education's custom fields,
  - documents and a photo are uploaded through signed URLs,
  - an application number and status are sent by SMS,
  - an optional application fee through OnlinePayments,
  - one click turns an approved application into an admission,
  - bot protection and limits per IP.
- **Rules**: `education.online_admission_open`, `education.application_fee`.

### EDU-4 Exam routine, admit cards, exam attendance (in `education_exams`)
- **Take from UERP**:
  - an exam schedule for each class, with no subject booked twice,
  - an admit card for each student,
  - marks can only be entered for students marked present.
- **Better**:
  - check room and invigilator clashes, using the timetable rooms,
  - block the admit card while fees are due,
  - bulk printing of admit cards (A4, 2 or 4 to a page),
  - exam attendance on a phone, offline-safe,
  - absent students get "Absent" on the mark sheet automatically.
- **Rules**: `education_exams.admit_card_requires_clear_dues`, `education_exams.marks_only_for_present`, `education_exams.room_can_be_shared`.
- **EDU-4a done (backend)**: see README "Exam routine, exam attendance and admit cards". Admit cards reuse Education's designer (kind `admit_card`, `{exam.*}` values from Exams through `DocumentDesk`), as the owner chose.
- **EDU-4b (screens)**: routine page (by class, room, invigilator; print), rooms and invigilators dialog, attendance on a phone (offline queue with op_id), admit card page (pick design and section, print 2 to an A4), `{exam.*}` in the designer's placeholder list and the admit_card kind label in the front end, the student's admit card in the portal, menu items, seat plan print. Leftover: an elective student's routine lists every paper of the class.

### EDU-5 Homework and live classes (in `education_lectures`)
- **Take from UERP**:
  - one submission per student,
  - checked uploads,
  - a teacher cannot have two live classes at the same time.
- **Better**:
  - a due date with a late flag,
  - the teacher gives marks and a comment in the same screen,
  - parents see pending homework in the portal,
  - a live class link (Zoom, Meet or Jitsi) as a plain URL, with no vendor lock-in,
  - attendance for the live class.
- **Rules**: `education_lectures.late_submission_allowed`, `education_lectures.max_upload_mb`.
- **EDU-5a done (backend)**: see README "Homework and live classes". Uploads reuse the lecture rules `max_file_kb` and `max_files` instead of a new `max_upload_mb`. Live class links are plain URLs; the owner said automatic Google Meet creation is not needed. A guardian reads homework (only the student answers) and may open a live class for the child.
- **EDU-5b (screens)**: homework page (list with counts, give dialog, checking screen with marks and comment per student, offline queue), live classes page (week list, schedule dialog, attendance after the class), portal pages `/portal/homework/{record}` and `/portal/live-classes/{record}` (pending work, answer form with files, "join now"), menu items under Lessons and homework, the How-to guides and the rules on the settings page.
- **EDU-5b done (screens)**: see README "Screens (EDU-5b)". The rules already show on the settings page under their categories (no own page). Offline checks and live attendance are two sync kinds; the phone keeps no answers. Leftovers: not browser-checked; homework marks into Exams later.

### EDU-0b Gap review of the modules we already have
- **Why**: the modules we built (Education, Student attendance, Fees, Exams, Lectures,
  Teacher feedback, Course registration, Website, HRM, Leave, Payroll, Accounting,
  Inventory, Fleet) were never compared screen by screen with UERP.
- **What**: for each module, compare its UERP file (screens, fields, rules, reports) with
  our screens and rules, and list what UERP has that we lack. Examples to check:
  - staff ID cards,
  - fee discounts per student,
  - the daily statement,
  - the merit list,
  - salary grades,
  - guardian fields.
- **Output**: a "Gaps" table in this file for each module. Each gap is marked one of:
  - **add**: becomes a small step, EDU-G1, EDU-G2 and so on,
  - **already done another way**: says where,
  - **not needed**: gives the reason.
- No code in this step. The owner picks which gaps to build, and in which order among the
  EDU steps.

### EDU-7 Student transport (`student_transport`)
- **Take from UERP**:
  - routes with stops,
  - a fare for each stop,
  - the transport fee is billed with the other fees.
- **Better**:
  - vehicles and drivers come from Fleet through its public service, with no shared tables,
  - fees are billed through EducationFees by event,
  - parents see the route, stop and driver's phone,
  - an absence or delay notice through Notices.
- **Data**: route ids live in a pivot table, not in comma lists.

### EDU-8 Library (`library`)
- **Take from UERP**:
  - books with copies,
  - issuing a book lowers the stock and returning it raises it,
  - members.
- **Better**:
  - each copy has its own accession number and barcode,
  - issuing is a phone scan, and works offline,
  - a due date with a fine, using the rule,
  - the fine is billed through EducationFees,
  - overdue SMS,
  - staff can borrow too,
  - Bangla book titles.
- **Rules**: `library.loan_days`, `library.max_books_per_member`, `library.fine_per_day` (money).
- **EDU-8a done (backend)**: see README "Library module". The owner asked for e-books now (PDF or
  EPUB per class, signed links, portal) and accepted the defaults: a "LIBRARY" fee head made by
  itself (frequency other) and "other" members. Fines are settled once: billed, paid at the desk or
  waived.
- **EDU-8b (screens) done** 2026-11-17: desk screen (scan card then book, phone camera, offline queue), books with
  copies and covers, members (add a class at once), books out, fines (take, waive, bill), e-books,
  report, portal page `/portal/library/{record}`, the "How to" guides, menu. Leftovers: holds,
  desk cash to Accounting, printing cards and spine labels. The phone camera reads barcodes where the browser can (Chrome on Android); elsewhere the number is typed or a scanner is used. Permissions-Policy now allows the camera for the app's own pages (`camera=(self)`).

### EDU-9 Hostel (`hostel`)
- **Take from UERP**: hostels, rooms and seats, and a cost for each seat billed with fees.
- **Better**:
  - a seat map,
  - seat move history,
  - billing through EducationFees,
  - a guardian visit log,
  - leave and out-pass for boarders (useful for madrasas),
  - meal charges added later as a rule-based fee head.

### EDU-10 Calendar (`calendar`)
- **Take from UERP**: events and holidays shown on the website.
- **Better**:
  - one academic calendar that StudentAttendance holidays and Exams read,
  - shown in the portal,
  - Bangla and English dates,
  - government holidays imported from a yearly list (data, not code).

### EDU-11 Complaints and front desk (`front_desk`)
- **Take from UERP**:
  - a visitor book with a check-out stamp,
  - phone calls and post,
  - a complaint with action and an action date.
- **Better**:
  - parents file complaints from the portal and follow their status,
  - a time limit for answers (a rule),
  - the visitor pass is printed with a QR code,
  - nothing personal goes to the logs.
- This module is useful for every sector, so it is not education-only.

### EDU-12 Syllabus and lesson plan (`lesson_plan`)
- **Take from UERP**:
  - lessons and topics for each class and subject,
  - a planned date and a done date for each topic,
  - inline status updates.
- **Better**:
  - progress in % for each teacher and section on the head's dashboard,
  - a topic can link to a lecture or homework,
  - parents see what was taught this week.

### EDU-13 Online exam (`online_exam`)
- **Take from UERP**:
  - a question bank,
  - published exams that are open only between their start and end dates,
  - a limit on attempts,
  - pass by percentage or by mark.
- **Better**:
  - MCQ, true/false and short answer,
  - questions and options shuffled,
  - a timer that survives a weak network (answers saved one by one with `op_id`),
  - auto-marking,
  - results can flow into EducationExams as one component,
  - Bangla questions.

### EDU-14 Scholarships (in `education_fees`)
- **Take from UERP**: donors, scholarships and the students who receive them.
- **Better**:
  - a scholarship is a discount or a paid-for amount on the fee bill,
  - the donor balance is kept in integer money,
  - approval uses maker-checker,
  - a donor report.

### EDU-15 Fixed assets (`fixed_assets`, every sector)
- **Take from UERP**: an asset register with categories and the person responsible.
- **Better**:
  - depreciation (method and rate come from rules, per country),
  - moves between branches,
  - a QR label,
  - disposal,
  - postings to Accounting by event.

### EDU-16 Education reports and recognition
- **Take from UERP**:
  - a filter for each year, class, section and month,
  - the daily statement,
  - a merit rank in the section and the class.
- **Better**:
  - one "রিপোর্ট" page that lists each module's reports through the existing module
    reports API,
  - the merit rank is worked out in PHP or behind a DB interface (no MySQL-only SQL),
  - an awards register (recognition) shown on the website.

## Every step: definition of done

These follow CLAUDE.md:
- reversible migrations,
- seeders for rules, permissions and the menu,
- Pest tests: happy path, validation, permission denied, module off (403), rule hierarchy,
  tenant and partner isolation, and portal users seeing only their own child's records,
- bn and en translations,
- a guide on every page,
- a README section,
- a note on future expansion.
