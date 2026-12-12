<?php

namespace Modules\Projects\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * Projects errors: a translated message (projects::projects.errors.*) that
 * says what to do next, and a stable code.
 */
class ProjectsException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'projects::projects.errors.'.$this->errorCode;
    }

    /** Projects run at a company or a branch that is open. */
    public static function notWorkplace(): self
    {
        return new self('not_workplace', 422, [], ['field' => 'unit_id']);
    }

    public static function projectNotFound(): self
    {
        return new self('project_not_found', 404);
    }

    public static function taskNotFound(): self
    {
        return new self('task_not_found', 404);
    }

    public static function templateNotFound(): self
    {
        return new self('template_not_found', 404, [], ['field' => 'template_id']);
    }

    public static function notTemplateOwner(): self
    {
        return new self('not_template_owner', 422);
    }

    public static function versionConflict(): self
    {
        return new self('version_conflict', 409);
    }

    public static function wrongStep(string $status): self
    {
        return new self('wrong_step', 409, ['status' => __("projects::projects.statuses.{$status}")]);
    }

    /** Tasks change only while the project is planned, active or on hold. */
    public static function projectClosed(): self
    {
        return new self('project_closed', 409);
    }

    public static function datesOrder(): self
    {
        return new self('dates_order', 422, [], ['field' => 'due_on']);
    }

    public static function clientNeeded(): self
    {
        return new self('client_needed', 422, [], ['field' => 'client_contact_id']);
    }

    public static function clientUnknown(): self
    {
        return new self('client_unknown', 422, [], ['field' => 'client_contact_id']);
    }

    /** Only people who may work on projects here can be given a task or lead a project. */
    public static function notAssignable(): self
    {
        return new self('not_assignable', 422, [], ['field' => 'user_ids']);
    }

    public static function tooManyAssignees(int $max): self
    {
        return new self('too_many_assignees', 422, ['max' => $max], ['field' => 'user_ids']);
    }

    public static function tooManyTasks(int $max): self
    {
        return new self('too_many_tasks', 422, ['max' => $max]);
    }

    public static function itemNotFound(): self
    {
        return new self('item_not_found', 404);
    }

    public static function tooManyItems(int $max): self
    {
        return new self('too_many_items', 422, ['max' => $max]);
    }

    /** The rule projects.done_needs_checklist: tick every item first. */
    public static function checklistOpen(int $open): self
    {
        return new self('checklist_open', 409, ['count' => $open]);
    }

    /** Quotes need CRM on at the company. */
    public static function adviceNotFound(): self
    {
        return new self('advice_not_found', 404);
    }

    public static function adviceDecided(): self
    {
        return new self('advice_decided', 409);
    }

    public static function adviceCurrency(): self
    {
        return new self('advice_currency', 422);
    }

    /** A client the portal member is not linked to: the same answer either way. */
    public static function portalClientNotFound(): self
    {
        return new self('portal_client_not_found', 404);
    }

    public static function crmOff(): self
    {
        return new self('crm_off', 422);
    }

    /** Invoices need Accounting on and its books set up at the company. */
    public static function booksOff(): self
    {
        return new self('books_off', 422);
    }

    /** Quotes and invoices go to a client kept in CRM (add the client there first). */
    public static function clientNotInCrm(): self
    {
        return new self('client_not_in_crm', 422, [], ['field' => 'client_contact_id']);
    }

    public static function requestNotFound(): self
    {
        return new self('request_not_found', 404);
    }

    /** Already accepted, declined or cancelled. */
    public static function requestClosed(): self
    {
        return new self('request_closed', 409);
    }

    /** Results go back only for a project opened from a connected client's request. */
    public static function notConnectedProject(): self
    {
        return new self('not_connected_project', 422);
    }

    public static function quoteNotOfProject(): self
    {
        return new self('quote_not_of_project', 404);
    }

    /** Only a quotation still draft or sent goes to the client (an estimate is made a quotation first). */
    public static function quoteNotSendable(): self
    {
        return new self('quote_not_sendable', 409);
    }

    public static function invoiceNotOfProject(): self
    {
        return new self('invoice_not_of_project', 404);
    }

    public static function invoiceNotSendable(): self
    {
        return new self('invoice_not_sendable', 409);
    }

    public static function connectionClosed(): self
    {
        return new self('connection_closed', 409);
    }

    public static function memberNotFound(): self
    {
        return new self('member_not_found', 404);
    }

    /** PJ-2: managers and members work on projects here; viewers at least see them. */
    public static function notTeamable(): self
    {
        return new self('not_teamable', 422, [], ['field' => 'user_id']);
    }

    public static function alreadyOnTeam(): self
    {
        return new self('already_on_team', 409, [], ['field' => 'user_id']);
    }

    public static function teamFull(int $max): self
    {
        return new self('team_full', 422, ['max' => $max]);
    }

    /** The project's manager stays a team manager (choose another project manager first). */
    public static function projectManagerStays(): self
    {
        return new self('project_manager_stays', 409);
    }

    /** Their open tasks go to someone else first. */
    public static function memberHasTasks(int $open): self
    {
        return new self('member_has_tasks', 409, ['count' => $open]);
    }

    /** Tasks go only to the project's managers and members. */
    public static function notOnTeam(): self
    {
        return new self('not_on_team', 422, [], ['field' => 'user_ids']);
    }

    public static function milestoneNotFound(): self
    {
        return new self('milestone_not_found', 404, [], ['field' => 'milestone_id']);
    }

    public static function tooManyMilestones(int $max): self
    {
        return new self('too_many_milestones', 422, ['max' => $max]);
    }

    /** A billed milestone's money is Accounting's: it no longer changes. */
    public static function milestoneBilled(): self
    {
        return new self('milestone_billed', 409);
    }

    public static function fileNotFound(): self
    {
        return new self('file_not_found', 404);
    }

    public static function tooManyFiles(int $max): self
    {
        return new self('too_many_files', 422, ['max' => $max]);
    }

    /** A milestone with no amount has nothing to bill. */
    public static function milestoneNoAmount(): self
    {
        return new self('milestone_no_amount', 422, [], ['field' => 'amount_minor']);
    }

    /** Milestones, team roles and a step's milestone belong to project templates only. */
    public static function notProjectTemplate(): self
    {
        return new self('not_project_template', 422, [], ['field' => 'milestones']);
    }

    public static function tooManyTemplateSteps(int $max): self
    {
        return new self('too_many_template_steps', 422, ['max' => $max], ['field' => 'steps']);
    }

    /** The milestones' shares of the price add up to more than 100 %. */
    public static function sharesOver(): self
    {
        return new self('shares_over', 422, [], ['field' => 'milestones']);
    }

    /** A step names a milestone the template does not have. */
    public static function stepMilestone(int $index): self
    {
        return new self('step_milestone', 422, ['step' => $index + 1], ['field' => "steps.{$index}.milestone"]);
    }

    public static function noStepsChosen(): self
    {
        return new self('no_steps_chosen', 422, [], ['field' => 'steps']);
    }

    // PJ-6: timesheets.
    public static function timeNotFound(): self
    {
        return new self('time_not_found', 404);
    }

    /** Only the project's managers and members write time on it, while it is open. */
    public static function cannotLogTime(): self
    {
        return new self('cannot_log_time', 403);
    }

    public static function notYourTime(): self
    {
        return new self('not_your_time', 403);
    }

    public static function timeInFuture(): self
    {
        return new self('time_in_future', 422, [], ['field' => 'worked_on']);
    }

    public static function timeTooOld(int $days): self
    {
        return new self('time_too_old', 422, ['days' => $days], ['field' => 'worked_on']);
    }

    public static function dayTooLong(int $max, int $used): self
    {
        return new self('day_too_long', 422, ['max' => intdiv($max, 60), 'left' => max(0, $max - $used)], ['field' => 'minutes']);
    }

    /** Submitted or approved time no longer changes (approved: until a manager unlocks it). */
    public static function timeLocked(): self
    {
        return new self('time_locked', 409);
    }

    public static function timeBilled(): self
    {
        return new self('time_billed', 409);
    }

    public static function timeNotWaiting(): self
    {
        return new self('time_not_waiting', 409);
    }

    public static function timeNotApproved(): self
    {
        return new self('time_not_approved', 409);
    }

    public static function nothingToSubmit(): self
    {
        return new self('nothing_to_submit', 422);
    }

    public static function nothingToBill(): self
    {
        return new self('nothing_to_bill', 422);
    }

    public static function noHourlyRate(): self
    {
        return new self('no_hourly_rate', 422, [], ['field' => 'hourly_rate_minor']);
    }

    public static function budgetLineNotFound(): self
    {
        return new self('budget_line_not_found', 404);
    }

    public static function tooManyBudgetLines(int $max): self
    {
        return new self('too_many_budget_lines', 422, ['max' => $max]);
    }

    public static function costRateNotFound(): self
    {
        return new self('cost_rate_not_found', 404);
    }

    /** A cost rate is only for someone on a team of the company's projects. */
    public static function notOnAnyTeam(): self
    {
        return new self('not_on_any_team', 422, [], ['field' => 'user_id']);
    }

    /** Someone with projects.work changes only tasks they are on. */
    public static function notYourTask(): self
    {
        return new self('not_your_task', 403);
    }

    /** PJ-8: a task's start is on or before its due day. */
    public static function startsAfterDue(): self
    {
        return new self('starts_after_due', 422, [], ['field' => 'starts_on']);
    }

    public static function linkNotFound(): self
    {
        return new self('link_not_found', 404);
    }

    /** Both tasks of a link are of this project, and not the same task. */
    public static function badLink(): self
    {
        return new self('bad_link', 422, [], ['field' => 'to_task_id']);
    }

    public static function linkExists(): self
    {
        return new self('link_exists', 422, [], ['field' => 'to_task_id']);
    }

    /** The link would make a circle (A after B after ... after A). */
    public static function linkCircle(): self
    {
        return new self('link_circle', 422, [], ['field' => 'to_task_id']);
    }

    public static function tooManyLinks(int $max): self
    {
        return new self('too_many_links', 422, ['max' => $max]);
    }

    /** A task without any day cannot be placed on the chart. */
    public static function noDates(): self
    {
        return new self('no_dates', 422, [], ['field' => 'starts_on']);
    }
}
