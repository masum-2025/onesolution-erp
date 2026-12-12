<?php

use Illuminate\Support\Facades\Route;
use Modules\Projects\Http\Controllers\BudgetController;
use Modules\Projects\Http\Controllers\FileController;
use Modules\Projects\Http\Controllers\GanttController;
use Modules\Projects\Http\Controllers\InboxController;
use Modules\Projects\Http\Controllers\MilestoneController;
use Modules\Projects\Http\Controllers\MoneyController;
use Modules\Projects\Http\Controllers\PortalProjectController;
use Modules\Projects\Http\Controllers\ProjectController;
use Modules\Projects\Http\Controllers\TaskController;
use Modules\Projects\Http\Controllers\TeamController;
use Modules\Projects\Http\Controllers\TemplateController;
use Modules\Projects\Http\Controllers\TimesheetController;

/*
| Projects API (loaded by ProjectsServiceProvider under /api, group "api"):
| a signed-in organization context, the module on there (403 otherwise), and
| the permission checked in each controller at the unit concerned.
*/

Route::middleware(['auth:sanctum', 'org', 'module:projects'])
    ->prefix('organizations/{organization}/projects')
    ->group(function () {
        // Literal paths before {project}.
        Route::get('options', [ProjectController::class, 'options']);
        Route::get('clients', [ProjectController::class, 'clients']);
        Route::get('my-tasks', [TaskController::class, 'mine']);
        // Timesheets (PJ-6): the person's own week over all projects, and time waiting for their approval.
        Route::get('timesheet', [TimesheetController::class, 'week']);
        Route::get('timesheet/waiting', [TimesheetController::class, 'waiting']);
        // Budgets (PJ-7): what one hour of each person costs the company (projects.bill, payroll.view).
        Route::get('cost-rates', [BudgetController::class, 'rates']);
        // Renewal requests from connected clients (optional, over a business connection).
        Route::get('requests', [InboxController::class, 'index']);
        Route::get('templates', [TemplateController::class, 'index']);
        Route::get('templates/{template}', [TemplateController::class, 'show']);
        Route::get('', [ProjectController::class, 'index']);
        Route::get('{project}', [ProjectController::class, 'show']);
        Route::get('{project}/tasks/{task}/notes', [TaskController::class, 'notes']);
        Route::get('{project}/tasks/{task}/items', [TaskController::class, 'items']);
        // The project's quotes (CRM) and invoices (Accounting), PRJ-2.
        Route::get('{project}/team', [TeamController::class, 'index']);
        Route::get('{project}/milestones', [MilestoneController::class, 'index']);
        Route::get('{project}/money', [MoneyController::class, 'show']);
        // Files (PJ-5): the list (only the list is kept offline) and a short signed link to open one.
        Route::get('{project}/files', [FileController::class, 'index']);
        Route::get('{project}/files/{file}/link', [FileController::class, 'link']);
        Route::get('{project}/time', [TimesheetController::class, 'index']);
        Route::get('{project}/budget', [BudgetController::class, 'show']);
        // Gantt (PJ-8): tasks with their days, links and milestones in one answer (kept offline).
        Route::get('{project}/gantt', [GanttController::class, 'show']);

        Route::middleware('throttle:projects-writes')->group(function () {
            Route::post('clients', [ProjectController::class, 'addClient']);
            Route::post('requests/{incoming}/accept', [InboxController::class, 'accept']);
            Route::post('requests/{incoming}/decline', [InboxController::class, 'decline']);
            Route::post('timesheet/submit', [TimesheetController::class, 'submit']);
            Route::post('cost-rates', [BudgetController::class, 'setRate']);
            Route::delete('cost-rates/{rate}', [BudgetController::class, 'removeRate']);
            Route::post('templates', [TemplateController::class, 'store']);
            Route::patch('templates/{template}', [TemplateController::class, 'update']);
            Route::post('', [ProjectController::class, 'store']);
            Route::patch('{project}', [ProjectController::class, 'update']);
            Route::post('{project}/tasks', [TaskController::class, 'store']);
            Route::post('{project}/tasks/order', [TaskController::class, 'order']);
            // PJ-4: a template's steps as tasks here; a task kept as a template's step; the project as a template.
            Route::post('{project}/tasks/from-template', [TaskController::class, 'fromTemplate']);
            Route::post('{project}/tasks/{task}/to-template', [TaskController::class, 'toTemplate']);
            Route::post('{project}/to-template', [ProjectController::class, 'saveAsTemplate']);
            Route::patch('{project}/tasks/{task}', [TaskController::class, 'update']);
            Route::post('{project}/tasks/{task}/status', [TaskController::class, 'status']);
            Route::put('{project}/tasks/{task}/people', [TaskController::class, 'people']);
            Route::post('{project}/tasks/{task}/notes', [TaskController::class, 'addNote']);
            // The task's checklist (PJ-1): its people or a manager; "order" before {entry}.
            Route::post('{project}/tasks/{task}/items', [TaskController::class, 'addItem']);
            Route::post('{project}/tasks/{task}/items/order', [TaskController::class, 'orderItems']);
            Route::patch('{project}/tasks/{task}/items/{entry}', [TaskController::class, 'changeItem']);
            Route::delete('{project}/tasks/{task}/items/{entry}', [TaskController::class, 'removeItem']);
            Route::post('{project}/team', [TeamController::class, 'store']);
            Route::patch('{project}/team/{member}', [TeamController::class, 'update']);
            Route::delete('{project}/team/{member}', [TeamController::class, 'destroy']);
            // Milestones (PJ-3): kept by who runs the tasks; billing makes Accounting's invoice.
            Route::post('{project}/milestones', [MilestoneController::class, 'store']);
            Route::patch('{project}/milestones/{milestone}', [MilestoneController::class, 'update']);
            Route::post('{project}/milestones/{milestone}/status', [MilestoneController::class, 'status']);
            Route::post('{project}/milestones/{milestone}/bill', [MilestoneController::class, 'bill']);
            Route::delete('{project}/milestones/{milestone}', [MilestoneController::class, 'destroy']);
            Route::post('{project}/files', [FileController::class, 'store']);
            Route::patch('{project}/files/{file}', [FileController::class, 'update']);
            Route::delete('{project}/files/{file}', [FileController::class, 'destroy']);
            // Timesheets (PJ-6): own time; approval by who runs the tasks; rate and billing with projects.bill.
            Route::post('{project}/time', [TimesheetController::class, 'store']);
            Route::post('{project}/time/approve', [TimesheetController::class, 'approve']);
            Route::post('{project}/time/return', [TimesheetController::class, 'giveBack']);
            Route::post('{project}/time/bill', [TimesheetController::class, 'bill']);
            Route::patch('{project}/time/{entry}', [TimesheetController::class, 'update']);
            Route::delete('{project}/time/{entry}', [TimesheetController::class, 'destroy']);
            Route::post('{project}/time/{entry}/unlock', [TimesheetController::class, 'unlock']);
            Route::patch('{project}/rate', [TimesheetController::class, 'rate']);
            // Budget (PJ-7): lines changed by projects.bill, audited.
            Route::post('{project}/budget', [BudgetController::class, 'store']);
            Route::patch('{project}/budget/{line}', [BudgetController::class, 'update']);
            Route::delete('{project}/budget/{line}', [BudgetController::class, 'destroy']);
            // Gantt (PJ-8): who runs the tasks links them and moves them (later tasks only when asked).
            Route::post('{project}/links', [GanttController::class, 'storeLink']);
            Route::delete('{project}/links/{link}', [GanttController::class, 'destroyLink']);
            Route::post('{project}/tasks/{task}/schedule', [GanttController::class, 'schedule']);
            Route::post('{project}/quotes', [MoneyController::class, 'quote'])->name('projects.quote');
            Route::post('{project}/quotes/{quote}/send', [MoneyController::class, 'sendQuote']);
            Route::post('{project}/invoices/{invoice}/send', [MoneyController::class, 'sendInvoice']);
            // A connected client's payment advice: record or not-received.
            Route::post('{project}/advices/{advice}/{step}', [MoneyController::class, 'decideAdvice']);
            Route::post('{project}/invoices', [MoneyController::class, 'invoice'])->name('projects.invoice');
            Route::post('{project}/client/crm', [MoneyController::class, 'clientToCrm']);
            Route::post('{project}/result', [InboxController::class, 'result']);
            // Literal "tasks" above: this is start, hold, resume, finish, cancel or reopen.
            Route::post('{project}/{step}', [ProjectController::class, 'step']);
        });
    });

/*
| A client's projects in the company's portal (B2B2C): portal members only
| (the API refuses them everything else), with the portal and Projects on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:projects'])
    ->get('portal/projects', [PortalProjectController::class, 'show']);
