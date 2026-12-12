# Plan: Projects, the next steps (PJ)

Status: DRAFT 2026-12-11, waiting for "go".
Build one step at a time, in list order (`a` = backend, `b` = screens). Step prefix: `PJ`.

**Today the module has:** projects with a number, client (CRM contact or a typed name), manager and
dates; a task board (status columns, drag and drop, several people per task, notes, overdue alert);
"My tasks"; task-list templates; quotes, invoices and payment advice to connected clients; the
client portal; dashboard widgets; Easy Bangla; 16 tests.

**Not there yet:** a fix for one bug, subtasks, a project team, milestones, full project templates,
files, timesheets, budget against actual cost, and a Gantt chart with task links.

## 1. Business logic

| Who | Level | Roles | Main job |
|---|---|---|---|
| Company running projects | Company, branch, department | project manager (`projects.manage`), team member (`projects.work`), billing (`projects.bill`), setup (`projects.configure`) | plan, do and bill the work |
| Client of the company | Portal user (`ClientSubjects`) | client | follow their own projects |
| Partner | Partner | partner admin | ship starter templates for its clients (data) |

**Sectors:** consultancy, IT and agencies, construction and interior work, events, and factories'
own internal projects (a new line, a buyer audit). Nothing here is sector-specific in code: the
sector only decides which starter templates are offered (data file).

**Plans:** Projects is on today's plans. New parts follow the module: no new plan gates unless the
user asks (open question 6).

**Differs by country, language or partner (rules or data):** working days and holidays (from
Calendar when it is on), currency of hourly rates and budgets, tax on billed hours (Accounting),
how many days back a timesheet may be changed, maximum file size, starter templates and their
language.

## 2. Steps

### PJ-0: bug: the administrator cannot add a client (≈30–45 min, one part; user 2026-12-11: do it later, not first)

The administrator role template grants `*.view`, `*.manage`, `*.use` and `*.export`, but no
`*.edit`. So an administrator has `crm.manage` but not `crm.edit`, and the "+" that adds a client
in the project dialog is hidden. Found on the live server 2026-12-11.

- Add `*.edit` to the administrator template, and check every other template for the same gap
  (dealer, trade schemes and others).
- Check that `access:sync` adds the missing permission to existing roles cloned from the template
  and does not touch roles a company changed itself. If it does not, add the missing permissions
  through an upgrade step instead.
- Tests: the administrator gets the "+" for a client; a role the company changed by hand is left
  alone.

### PJ-1: subtasks and checklists (a ≈1.5h, b ≈1.5h)

- `prj_task_items`: task_id, title, done_at, done_by, sort_order, op_id, version.
- Checklist in the task drawer; "3/5" on the task card; a task cannot be marked done with open
  items when the rule `projects.done_needs_checklist` is on (default off).
- Rule `projects.max_checklist_items` (default 50).

### PJ-2: project team (a ≈1.5h, b ≈1h)

Done 2026-12-12 (PJ-2a c09ae389, PJ-2b a2cb3c8b). PJ-1 done the same day (5e388639).

- `prj_members`: project_id, user_id, role (`manager`, `member`, `viewer`), added_by.
- Tasks can only be given to team members. The team sees the project even without branch-wide
  rights; a viewer only reads.
- Today's assignees become team members when the migration runs (no data lost).

### PJ-3: milestones and milestone billing (a ≈2h, b ≈1.5h)

PJ-3a (backend) and PJ-3b (screens) done 2026-12-12.

- `prj_milestones`: project_id, title, due_on, amount (minor units) + currency, status, invoice_id.
- Tasks can belong to a milestone; progress = done tasks / all tasks.
- "Bill this milestone" makes an invoice through Accounting's public service (the same path quotes
  and invoices use today); a money record is append-only.
- Audit on billing. Portal: the client sees milestones and their dates (rule
  `projects.portal_shows_milestones`, default on).

### PJ-4: full project templates (a ≈2h, b ≈2h)

Agreed 2026-12-12: task templates stay (two tabs: task templates, project templates); a running
project also takes steps from a template ("Add tasks from template") and a task can be kept as a
template step. Dates in plain days for now (working days need a new Calendar service, later);
starter sectors: consultancy, IT/agency, construction, events; steps added to a running project
count from today (from its start while planned). Split 4a backend, 4b screens, 4c starter data.
PJ-4a, 4b and 4c done 2026-12-12 (starters: no consultancy/IT/construction/event sectors exist, so rule
projects.starter_templates picks them; a partner's own written starters are left for later).

Today a template is a name plus a task list. A full template holds a whole project shape:

- tasks with checklists (PJ-1), team roles to fill (PJ-2), milestones with a day offset and a share
  of the price (PJ-3), and a planned length in days;
- **"Save this project as a template"** from any project;
- **"New project from template"**: pick a start date and every date moves with it (working days
  when Calendar is on);
- starter templates per sector shipped as data (`database/seeders/data/project-templates.php`),
  copied into a company when it turns the module on; a partner can ship its own;
- template versions: a project keeps the version it was made from; changing a template never
  changes running projects.

### PJ-5: files on projects and tasks (a ≈1.5h, b ≈1h)

PJ-5a (backend) done 2026-12-12: PDF, pictures, DOCX, XLSX, PPTX only (no ZIP or CSV); a closed
project keeps its files (no removal). Rules `max_file_mb`, `max_files`, `portal_shows_files`.
PJ-5b (screens) done 2026-12-12: Files card, files in the task panel, shared files in the portal.

- Stored outside public, served by signed URLs, type and size checked
  (rule `projects.max_file_mb`, default 10); offline: only the file list is cached, never the file.
- The client sees only the files marked "share with client".
- Reuse the storage pattern of an existing module's documents service; no new upload code.

### PJ-6: timesheets (a ≈2.5h, b ≈2h)

PJ-6a (backend) done 2026-12-12: own time per day (rules `timesheet_edit_days`, `timesheet_max_day_minutes`),
week by `regional.week_start`, week sent, approved/returned per entry, unlock with a reason, hourly rate
per project (`projects.bill`), billing one line per task. Attendance timer link left for later (its
timer is a whole working day, not a task).
PJ-6b (screens) done 2026-12-12: Time card on the project page and in the task panel (log, change,
remove with undo, approve/return, unlock with a reason, hourly rate, bill hours), "My timesheet" page
(`/projects/timesheet`: day cards for the week, send week; "To approve" tab), menu link, guide.

- `prj_time_entries`: project_id, task_id, user_id, worked_on, minutes, note, billable,
  op_id, base_version (offline-capable).
- "Log time" on a task and a weekly sheet per person; the manager approves; after approval the
  entry is locked. Rule `projects.timesheet_edit_days` (default 7) sets how far back a person may
  change their own entries.
- Billable hours × the project's hourly rate (data per project, minor units) can go on an invoice.
- Optional: a running attendance timer (ATT-4a) can be stopped onto a task; only through the
  Attendance module's public contract (open question 1).

### PJ-7: budget against actual cost (a ≈2.5h, b ≈1.5h)

- `prj_budget_lines`: project_id, category, amount (minor units) + currency.
- Actual cost comes from:
  - approved time × cost rate;
  - expenses and purchases marked "for this project", through a contract (`CostTargets`) that
    Expenses and Procurement read. Projects never writes their tables (open question 2).
- Screen: budget, spent, left, % used, with a warning at the rule `projects.budget_warn_percent`
  (default 80).

### PJ-8: Gantt chart and task links (a ≈2h, b ≈3h)

PJ-8a (backend) done 2026-12-12: `prj_tasks.starts_on`; `prj_task_links` (finish_to_start only,
circles refused, rule `projects.max_task_links`); `GET {project}/gantt` (tasks, links with "clash",
milestones, today, week start); `POST {project}/tasks/{task}/schedule` with `preview` (lists what
moves) or `move_following`; done tasks never move, tasks only pushed later; plain days. Agreed
defaults: no lag, links not in templates, no Gantt in the portal, a link only warns (never blocks).
PJ-8b (screens) done 2026-12-12: "Board / Gantt" switch on the project page (?view=gantt), own SVG chart
loaded lazily (day/week size, today line, milestones, arrows, red dashed arrow for a clash, drag a bar
or its end, "move them too / only this task" dialog, undo), date-ordered list on phones, "Order of
work" in the task panel (add/remove with undo, circles left out), start day in the task form, guide.

- `prj_task_links`: from_task, to_task, type `finish_to_start`; cycles are refused.
- Moving a task can move the tasks after it (asked, never silent).
- Chart: our own small SVG (no new library, lazy-loaded); on phones a date-ordered list instead.
  Right-to-left ready.

**Total:** about 30–34 hours of work. PJ-0 is done later (user, 2026-12-11).

## 3. Technology

- Everything stays in `Modules/Projects`; other modules only through events, contracts or public
  services (Accounting invoices, Calendar working days, Attendance timer, Expenses and Procurement
  cost targets).
- Every new table uses ULID, `BelongsToOrganization`, `$fillable`, money in minor units with a
  currency code, UTC timestamps, and no vendor-specific SQL.
- Turning a module off: with Projects off, nothing shows and no jobs run. With Calendar off, dates
  use plain days; with Accounting off, the billing buttons hide; with Expenses or Procurement off,
  those cost sources are skipped. Turning off never deletes data.
- Writes from phones carry `op_id` and `base_version` (checklists, time entries).
- Translations in bn and en; Easy Bangla for every new screen.

## 4. Security

- Tenant and partner isolation tests for every new table.
- Policy checks permission, organization scope and module on; a team viewer is read-only.
- Form Requests reject unknown fields; org IDs come from the context, never the request.
- Audit: milestone billing, rate changes, timesheet approval and unlock, budget changes.
- Portal clients see only their own projects; files only when shared (policy tests).
- Cost rates are pay data: only `projects.bill` and `payroll.view` may see them. Others see hours,
  never money.

## 5. Easy to use

- Every main job in three steps or fewer, on a phone.
- Loading, empty and error states on every screen. Destructive actions ask first, with undo where
  possible.
- Each setting shows where its value comes from.

## 6. Open questions (defaults in brackets)

1. Timesheets: link to the attendance timer? [yes, optional, when Attendance is on]
2. Budget actuals from Expenses and Procurement: add a "for project" choice there through a
   contract? [yes; that touches those two modules' screens through the contract only]
3. Cost rate per person: from Payroll (salary) or a separate rate typed per person?
   [a separate rate, so salary stays private]
4. Starter templates: which sectors first? [consultancy, IT and agency, construction, event]
5. Gantt: our own SVG, or a library (needs your approval)? [our own]
6. Plans: should timesheets, budgets or Gantt be on higher plans only? [no, same as Projects]

## 7. Future expansion

A new sector, country or partner needs no code change: starter templates are data, numbers are
rules, working days come from Calendar, and money uses the company currency.
