<?php

namespace Modules\Merchandising\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Models\TnaPlan;
use Modules\Merchandising\Models\TnaTask;
use Modules\Merchandising\Models\TnaTemplate;

/**
 * An order's TNA plan: the template's milestones, each planned at its
 * anchor date (ship date or order date) plus its days. One plan per order.
 * When the ship date moves (an amendment, or a re-plan after the factory
 * changed it), milestones not done yet move with it; done ones keep their
 * dates. A milestone's state is worked out on reading: done, late (past
 * its date), due (within rule merchandising.tna_warning_days) or waiting.
 */
class TnaPlans
{
    /** Orders still being made: their milestones count. */
    public const OPEN_ORDERS = ['draft', 'confirmed', 'in_production'];

    public function __construct(
        private Merchandise $merchandise,
        private TnaTemplates $templates,
        private BuyerOrders $orders,
        private AuditLogger $audit,
    ) {}

    public function of(Organization $company, string $orderId): ?TnaPlan
    {
        return $this->merchandise->query(TnaPlan::class, $company)->where('factory_order_id', $orderId)->first();
    }

    /** @return Collection<int, TnaTask> */
    public function tasksOf(Organization $company, TnaPlan $plan): Collection
    {
        return $this->merchandise->query(TnaTask::class, $company)->where('plan_id', $plan->getKey())->orderBy('planned_on')->orderBy('sort_order')->get();
    }

    /**
     * The plan of an order from a template (given, or the unit's rule
     * merchandising.default_tna_template). The same op id again returns it.
     *
     * @param  array<string, mixed>  $order  BuyerOrders::summary().
     */
    public function create(Organization $company, array $order, ?string $templateId, User $actor, ?string $opId = null): TnaPlan
    {
        if ($opId !== null) {
            $done = $this->merchandise->query(TnaPlan::class, $company)->where('op_id', $opId)->first();
            if ($done !== null) {
                return $done;
            }
        }
        if ($order['ship_on'] === null) {
            throw MerchandisingException::noShipDate();
        }
        $unit = $this->merchandise->unit($order['unit_id']);
        $template = $this->template($company, $unit, $templateId);
        $tasks = $this->templates->tasksOf($company, $template);

        return $this->merchandise->transaction($company, function () use ($company, $order, $template, $tasks, $actor, $opId) {
            if ($this->merchandise->query(TnaPlan::class, $company)->where('factory_order_id', $order['id'])->lockForUpdate()->exists()) {
                throw MerchandisingException::tnaExists();
            }
            $plan = new TnaPlan;
            $plan->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $order['unit_id'], 'factory_order_id' => $order['id'], 'template_id' => $template->getKey(),
                'ship_on' => $order['ship_on'], 'order_on' => $order['order_on'], 'created_by' => $actor->getKey(), 'op_id' => $opId, 'version' => 1,
            ])->save();
            foreach ($tasks as $line) {
                (new TnaTask([
                    'organization_id' => $company->getKey(), 'plan_id' => $plan->getKey(), 'code' => $line->code, 'anchor' => $line->anchor,
                    'offset_days' => $line->offset_days, 'department' => $line->department, 'is_critical' => $line->is_critical, 'sort_order' => $line->sort_order,
                    'planned_on' => self::plannedOn($line->anchor, $line->offset_days, $plan->ship_on, $plan->order_on)->toDateString(), 'version' => 1,
                ]))->putTexts('name', $line->texts('name'))->save();
            }
            $this->audit->record('merchandising.tna_created', $plan, new: ['order_id' => $order['id'], 'template' => $template->code, 'ship_on' => $order['ship_on']],
                actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /**
     * Milestones not done yet counted again from the order's ship date now
     * (it moved in the factory or by an amendment). Null version = not checked.
     */
    public function shift(Organization $company, TnaPlan $plan, string $shipOn, ?int $baseVersion, User $actor): TnaPlan
    {
        return $this->merchandise->transaction($company, function () use ($company, $plan, $shipOn, $baseVersion, $actor) {
            $plan = $this->merchandise->locked($company, $plan, $baseVersion);
            $old = $plan->ship_on->toDateString();
            $plan->forceFill(['ship_on' => $shipOn, 'version' => $plan->version + 1])->save();
            $moved = 0;
            foreach ($this->tasksOf($company, $plan) as $task) {
                if ($task->actual_on !== null) {
                    continue;
                }
                $planned = self::plannedOn($task->anchor, $task->offset_days, $plan->ship_on, $plan->order_on)->toDateString();
                if ($planned !== $task->planned_on->toDateString()) {
                    $task->forceFill(['planned_on' => $planned, 'version' => $task->version + 1])->save();
                    $moved++;
                }
            }
            $this->audit->record('merchandising.tna_shifted', $plan, old: ['ship_on' => $old], new: ['ship_on' => $shipOn, 'moved' => $moved], actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /**
     * A milestone done (actual date) or noted by whoever does it; who owns it
     * and its planned date only by a merchandiser ($manages).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateTask(Organization $company, TnaTask $task, int $baseVersion, array $data, bool $manages, User $actor): TnaTask
    {
        if (! $manages && array_intersect_key($data, array_flip(['owner_id', 'planned_on'])) !== []) {
            throw MerchandisingException::merchandiserOnly();
        }
        if (! empty($data['owner_id']) && ! $this->merchandise->isMember($company, $data['owner_id'])) {
            throw ValidationException::withMessages(['owner_id' => __('merchandising::merchandising.validation.member')]);
        }
        if (! empty($data['actual_on']) && CarbonImmutable::parse($data['actual_on'], 'UTC')->gt($this->merchandise->today($company))) {
            throw ValidationException::withMessages(['actual_on' => __('merchandising::merchandising.validation.not_future')]);
        }

        return $this->merchandise->transaction($company, function () use ($company, $task, $baseVersion, $data, $actor) {
            $task = $this->merchandise->locked($company, $task, $baseVersion);
            $old = $this->taskValues($task);
            $task->fill(array_intersect_key($data, array_flip(['actual_on', 'note', 'owner_id', 'planned_on'])));
            $task->version++;
            $task->save();
            $this->audit->record('merchandising.tna_task_updated', $task, old: $old, new: $this->taskValues($task), actor: $actor, organizationId: $company->getKey());

            return $task;
        });
    }

    /**
     * Milestones not done of open orders in these units, late or due within
     * the warning days, earliest first; for one person only when $ownerId is given.
     *
     * @param  list<string>  $unitIds
     * @return list<array{task: TnaTask, plan: TnaPlan, state: string}>
     */
    public function due(Organization $company, array $unitIds, int $warningDays, ?string $ownerId = null): array
    {
        $today = $this->merchandise->today($company);
        $plans = $this->merchandise->query(TnaPlan::class, $company)->whereIn('unit_id', $unitIds)->get()->keyBy('id');
        if ($plans->isEmpty()) {
            return [];
        }
        $open = collect($this->orders->list($company, $unitIds, self::OPEN_ORDERS, $plans->pluck('factory_order_id')->all()))->pluck('id')->all();
        $plans = $plans->filter(fn (TnaPlan $plan) => in_array($plan->factory_order_id, $open, true));

        return $this->merchandise->query(TnaTask::class, $company)->whereIn('plan_id', $plans->keys()->all())->whereNull('actual_on')
            ->where('planned_on', '<=', $today->addDays($warningDays)->toDateString())
            ->when($ownerId !== null, fn ($query) => $query->where('owner_id', $ownerId))
            ->orderBy('planned_on')->limit(500)->get()
            ->map(fn (TnaTask $task) => ['task' => $task, 'plan' => $plans[$task->plan_id], 'state' => self::state($task, $today, $warningDays)])->all();
    }

    /** done, late, due (within the warning days) or waiting. */
    public static function state(TnaTask $task, CarbonImmutable $today, int $warningDays): string
    {
        return match (true) {
            $task->actual_on !== null => 'done',
            $task->planned_on->lt($today) => 'late',
            $task->planned_on->lte($today->addDays($warningDays)) => 'due',
            default => 'waiting',
        };
    }

    public static function plannedOn(string $anchor, int $offsetDays, CarbonImmutable $shipOn, CarbonImmutable $orderOn): CarbonImmutable
    {
        return ($anchor === 'order_on' ? $orderOn : $shipOn)->addDays($offsetDays);
    }

    private function template(Organization $company, Organization $unit, ?string $templateId): TnaTemplate
    {
        $query = $this->merchandise->query(TnaTemplate::class, $company);
        if ($templateId !== null) {
            $template = $query->whereKey($templateId)->first() ?? throw MerchandisingException::notFound('template');
        } else {
            $code = $this->merchandise->rule('default_tna_template', $unit);
            $template = is_string($code) && $code !== '' ? $query->where('code', mb_strtoupper($code))->first() : null;
            if ($template === null) {
                throw MerchandisingException::templateNeeded();
            }
        }
        if (! $template->is_active) {
            throw MerchandisingException::templateInactive($template->code);
        }

        return $template;
    }

    /** @return array<string, mixed> */
    private function taskValues(TnaTask $task): array
    {
        return [
            'code' => $task->code, 'planned_on' => $task->planned_on?->toDateString(), 'actual_on' => $task->actual_on?->toDateString(),
            'owner_id' => $task->owner_id, 'note' => $task->note,
        ];
    }
}
