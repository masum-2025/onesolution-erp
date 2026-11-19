<?php

namespace Modules\Merchandising\Http;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Crm\Services\Organizations;
use Modules\Merchandising\Models\Amendment;
use Modules\Merchandising\Models\Booking;
use Modules\Merchandising\Models\Inquiry;
use Modules\Merchandising\Models\Quotation;
use Modules\Merchandising\Models\TnaPlan;
use Modules\Merchandising\Models\TnaTask;
use Modules\Merchandising\Models\TnaTemplate;
use Modules\Merchandising\Models\TnaTemplateTask;
use Modules\Merchandising\Services\Amendments;
use Modules\Merchandising\Services\TnaPlans;

/**
 * What the screens get: records with dates as Y-m-d, money as minor units
 * with the currency, names in the reader's language, and "can" flags for
 * the buttons (the API checks again). Buyer names come from CRM, people's
 * names from their accounts (by id).
 */
class MerchandisingPresenter
{
    public function __construct(private Organizations $buyers) {}

    /** @return array<string, array{id: string, name: string}> Buyers by id. */
    public function buyers(Organization $company, array $ids): array
    {
        return $ids === [] ? [] : $this->buyers->many($company, array_values(array_unique($ids)));
    }

    /** @return array<string, string> People's names by id. */
    public function people(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : User::query()->whereKey($ids)->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
    }

    /**
     * @param  array<string, array<string, mixed>>  $buyers
     * @param  array<string, string>  $people
     * @param  list<array<string, mixed>>|null  $quotations
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function inquiry(Inquiry $inquiry, array $buyers, array $people, ?array $quotations = null, array $can = [], ?array $style = null): array
    {
        return [
            'id' => $inquiry->getKey(), 'number' => $inquiry->number, 'unit_id' => $inquiry->unit_id, 'status' => $inquiry->status,
            'buyer_id' => $inquiry->buyer_id, 'buyer' => $buyers[$inquiry->buyer_id]['name'] ?? null,
            'style_id' => $inquiry->style_id, 'title' => $inquiry->title, 'season' => $inquiry->season, 'quantity' => $inquiry->quantity,
            'currency_code' => $inquiry->currency_code, 'target_price_minor' => $inquiry->target_price_minor,
            'target_ship_on' => $inquiry->target_ship_on?->toDateString(), 'received_on' => $inquiry->received_on->toDateString(),
            'merchandiser_id' => $inquiry->merchandiser_id, 'merchandiser' => $people[$inquiry->merchandiser_id] ?? null,
            'lost_reason' => $inquiry->lost_reason, 'factory_order_id' => $inquiry->factory_order_id, 'note' => $inquiry->note,
            'version' => $inquiry->version,
            ...($style === null ? [] : ['style' => ['id' => $style['id'], 'code' => $style['code'], 'name' => $style['name'], 'variant_values' => $style['variant_values']]]),
            ...($quotations === null ? [] : ['quotations' => $quotations]),
            ...($can === [] ? [] : ['can' => $can]),
        ];
    }

    /**
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function quotation(Quotation $quotation, array $can = []): array
    {
        return [
            'id' => $quotation->getKey(), 'inquiry_id' => $quotation->inquiry_id, 'number' => $quotation->number, 'revision' => $quotation->revision,
            'status' => $quotation->status, 'currency_code' => $quotation->currency_code, 'unit_price_minor' => $quotation->unit_price_minor,
            'quantity' => $quotation->quantity, 'total_minor' => $quotation->unit_price_minor * $quotation->quantity,
            'incoterm' => $quotation->incoterm, 'payment_terms' => $quotation->payment_terms, 'valid_until' => $quotation->valid_until->toDateString(),
            'return_reason' => $quotation->return_reason, 'reject_reason' => $quotation->reject_reason, 'note' => $quotation->note,
            'created_by' => $quotation->created_by, 'approved_by' => $quotation->approved_by,
            'sent_at' => $quotation->sent_at?->toIso8601String(), 'decided_at' => $quotation->decided_at?->toIso8601String(),
            'version' => $quotation->version, ...($can === [] ? [] : ['can' => $can]),
        ];
    }

    /**
     * @param  array<string, string>  $people
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function amendment(Amendment $amendment, array $people, array $can = []): array
    {
        return [
            'id' => $amendment->getKey(), 'factory_order_id' => $amendment->factory_order_id, 'sequence' => $amendment->sequence,
            'status' => $amendment->status, 'changes' => Amendments::readable($amendment->changes), 'reason' => $amendment->reason,
            'reject_reason' => $amendment->reject_reason, 'requested_by' => $amendment->requested_by, 'requester' => $people[$amendment->requested_by] ?? null,
            'decided_by' => $amendment->decided_by, 'decided_at' => $amendment->decided_at?->toIso8601String(),
            'created_at' => $amendment->created_at->toIso8601String(), 'version' => $amendment->version, ...($can === [] ? [] : ['can' => $can]),
        ];
    }

    /**
     * @param  Collection<int, TnaTask>  $tasks
     * @param  array<string, string>  $people
     * @param  array<string, bool>  $can  For the plan; tasks carry "edit".
     * @return array<string, mixed>
     */
    public function plan(TnaPlan $plan, Collection $tasks, CarbonImmutable $today, int $warningDays, array $people, array $can = []): array
    {
        $shaped = $tasks->map(fn (TnaTask $task) => $this->task($task, TnaPlans::state($task, $today, $warningDays), $people, (bool) ($can['tasks'] ?? false)))->values()->all();

        return [
            'id' => $plan->getKey(), 'factory_order_id' => $plan->factory_order_id, 'template_id' => $plan->template_id,
            'ship_on' => $plan->ship_on->toDateString(), 'order_on' => $plan->order_on->toDateString(), 'version' => $plan->version,
            'counts' => array_count_values(array_column($shaped, 'state')) + ['done' => 0, 'late' => 0, 'due' => 0, 'waiting' => 0],
            'tasks' => $shaped, ...($can === [] ? [] : ['can' => $can]),
        ];
    }

    /**
     * @param  array<string, string>  $people
     * @return array<string, mixed>
     */
    public function task(TnaTask $task, string $state, array $people, bool $edit = false): array
    {
        return [
            'id' => $task->getKey(), 'plan_id' => $task->plan_id, 'code' => $task->code, 'name' => $task->textIn('name'), 'names' => $task->texts('name'),
            'anchor' => $task->anchor, 'offset_days' => $task->offset_days, 'department' => $task->department, 'is_critical' => $task->is_critical,
            'planned_on' => $task->planned_on->toDateString(), 'actual_on' => $task->actual_on?->toDateString(), 'state' => $state,
            'owner_id' => $task->owner_id, 'owner' => $people[$task->owner_id] ?? null, 'note' => $task->note, 'version' => $task->version,
            'can' => ['edit' => $edit],
        ];
    }

    /**
     * @param  Collection<int, TnaTemplateTask>|null  $tasks
     * @return array<string, mixed>
     */
    public function template(TnaTemplate $template, ?Collection $tasks = null): array
    {
        return [
            'id' => $template->getKey(), 'code' => $template->code, 'name' => $template->textIn('name'), 'names' => $template->texts('name'),
            'is_active' => $template->is_active, 'version' => $template->version,
            ...($tasks === null ? [] : ['tasks' => $tasks->map(fn (TnaTemplateTask $task) => [
                'code' => $task->code, 'name' => $task->textIn('name'), 'names' => $task->texts('name'), 'anchor' => $task->anchor,
                'offset_days' => $task->offset_days, 'department' => $task->department, 'is_critical' => $task->is_critical,
            ])->values()->all()]),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $status  Procurement's summary of the requisition.
     * @return array<string, mixed>
     */
    public function booking(Booking $booking, ?array $status): array
    {
        return [
            'id' => $booking->getKey(), 'factory_order_id' => $booking->factory_order_id, 'requisition_id' => $booking->requisition_id,
            'requisition_number' => $status['number'] ?? null, 'requisition_status' => $status['status'] ?? null,
            'lines' => $status['lines'] ?? [], 'booked_by' => $booking->booked_by, 'booked_at' => $booking->created_at->toIso8601String(),
        ];
    }
}
