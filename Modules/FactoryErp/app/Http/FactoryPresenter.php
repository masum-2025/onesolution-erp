<?php

namespace Modules\FactoryErp\Http;

use Illuminate\Support\Collection;
use Modules\FactoryErp\Models\Attribute;
use Modules\FactoryErp\Models\AttributeSet;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\BomLine;
use Modules\FactoryErp\Models\BtbPurchaseOrder;
use Modules\FactoryErp\Models\Bundle;
use Modules\FactoryErp\Models\BundleMove;
use Modules\FactoryErp\Models\Capa;
use Modules\FactoryErp\Models\Cutting;
use Modules\FactoryErp\Models\CuttingLine;
use Modules\FactoryErp\Models\DefectType;
use Modules\FactoryErp\Models\Downtime;
use Modules\FactoryErp\Models\DowntimeReason;
use Modules\FactoryErp\Models\ExportDoc;
use Modules\FactoryErp\Models\ExportDocItem;
use Modules\FactoryErp\Models\Field;
use Modules\FactoryErp\Models\IncentiveClaim;
use Modules\FactoryErp\Models\IncomingDefect;
use Modules\FactoryErp\Models\IncomingInspection;
use Modules\FactoryErp\Models\IncomingRoll;
use Modules\FactoryErp\Models\InlineCheck;
use Modules\FactoryErp\Models\InlineDefect;
use Modules\FactoryErp\Models\Inspection;
use Modules\FactoryErp\Models\InspectionDefect;
use Modules\FactoryErp\Models\Issue;
use Modules\FactoryErp\Models\IssueLine;
use Modules\FactoryErp\Models\LayRoll;
use Modules\FactoryErp\Models\LcAmendment;
use Modules\FactoryErp\Models\LcPermit;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Models\Line;
use Modules\FactoryErp\Models\LineDay;
use Modules\FactoryErp\Models\Marker;
use Modules\FactoryErp\Models\MarkerRatio;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\Output;
use Modules\FactoryErp\Models\OutputLine;
use Modules\FactoryErp\Models\PieceTicket;
use Modules\FactoryErp\Models\Realisation;
use Modules\FactoryErp\Models\Receipt;
use Modules\FactoryErp\Models\ReceiptLine;
use Modules\FactoryErp\Models\Recut;
use Modules\FactoryErp\Models\Shipment;
use Modules\FactoryErp\Models\ShipmentCarton;
use Modules\FactoryErp\Models\Stage;
use Modules\FactoryErp\Models\StageMove;
use Modules\FactoryErp\Models\StageTemplate;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Services\Quality;
use Modules\FactoryErp\Services\Shipments;
use Modules\FactoryErp\Support\VariantKey;

/** Styles, orders, materials issued, lays cut and own fields as the screens read them. */
class FactoryPresenter
{
    /**
     * @param  Collection<int, BomLine>|null  $bom
     * @return array<string, mixed>
     */
    public function style(Style $style, ?Collection $bom = null): array
    {
        return [
            'id' => $style->getKey(),
            ...$style->only(['buyer_id', 'code', 'name', 'product_type', 'attribute_set_id', 'stage_template_id', 'consumption_basis', 'finished_item_id', 'note', 'is_active', 'version']),
            // Its attributes in order, each with its values: the parts of its variant keys.
            'variant_values' => VariantKey::axes($style),
            'extra' => (object) ($style->extra ?? []),
            ...($bom === null ? [] : ['bom' => $bom->map(fn (BomLine $line) => $line->only(['id', 'item_id', 'consumption_milli', 'wastage_bp', 'variant_key', 'note']))->values()]),
        ];
    }

    /**
     * @param  Collection<int, OrderLine>|null  $lines
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function order(Order $order, ?Collection $lines = null, array $extra = []): array
    {
        return [
            'id' => $order->getKey(),
            ...$order->only(['unit_id', 'number', 'buyer_id', 'style_id', 'po_number', 'currency', 'unit_price_minor', 'status', 'note', 'cancelled_reason', 'version']),
            'ship_on' => $order->ship_on->toDateString(),
            'confirmed_at' => $order->confirmed_at?->toIso8601String(),
            'extra' => (object) ($order->extra ?? []),
            ...($lines === null ? [] : [
                'lines' => $lines->map(fn (OrderLine $line) => $line->only(['variant_key', 'quantity']))->values(),
                'pieces' => (int) $lines->sum('quantity'),
                // Never above PHP's integers: pieces and price are bounded by validation.
                'value_minor' => (int) $lines->sum('quantity') * (int) $order->unit_price_minor,
            ]),
            ...$extra,
        ];
    }

    /**
     * @param  Collection<int, IssueLine>  $lines
     * @return array<string, mixed>
     */
    public function issue(Issue $issue, Collection $lines): array
    {
        return [
            'id' => $issue->getKey(),
            ...$issue->only(['order_id', 'warehouse_id', 'kind', 'cost_minor', 'currency', 'journal_id', 'note', 'created_by']),
            'issued_on' => $issue->issued_on->toDateString(),
            'created_at' => $issue->created_at?->toIso8601String(),
            'lines' => $lines->map(fn (IssueLine $line) => $line->only(['item_id', 'quantity_milli', 'cost_minor']))->values(),
        ];
    }

    /**
     * @param  Collection<int, CuttingLine>  $lines
     * @return array<string, mixed>
     */
    public function cutting(Cutting $cutting, Collection $lines, ?Collection $rolls = null, ?int $bundles = null): array
    {
        return [
            'id' => $cutting->getKey(),
            ...$cutting->only(['order_id', 'marker_id', 'lay_number', 'plies', 'pieces', 'used_milli', 'table_no', 'note', 'created_by', 'void_reason', 'version']),
            'cut_on' => $cutting->cut_on->toDateString(),
            'voided_at' => $cutting->voided_at?->toIso8601String(),
            'lines' => $lines->map(fn (CuttingLine $line) => $line->only(['variant_key', 'quantity']))->values(),
            ...($rolls === null ? [] : ['rolls' => $rolls->map(fn (LayRoll $roll) => $roll->only(['position', 'roll_no', 'shade', 'width_milli', 'used_milli', 'plies', 'end_bit_milli']))->values()]),
            ...($bundles === null ? [] : ['bundles' => $bundles]),
        ];
    }

    /**
     * @param  Collection<int, MarkerRatio>  $ratios
     * @return array<string, mixed>
     */
    public function marker(Marker $marker, Collection $ratios, bool $used = false, int $warnBelowBp = 0): array
    {
        return [
            'id' => $marker->getKey(),
            ...$marker->only(['order_id', 'code', 'item_id', 'length_milli', 'width_milli', 'efficiency_bp', 'pieces_per_ply', 'status', 'note', 'version']),
            'low_efficiency' => $marker->efficiency_bp !== null && $marker->efficiency_bp < $warnBelowBp,
            'used' => $used,
            'ratios' => $ratios->map(fn (MarkerRatio $ratio) => ['variant_key' => $ratio->variant_key, 'label' => VariantKey::label($ratio->variant_key), 'ratio' => $ratio->ratio])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function bundle(Bundle $bundle, int $recut = 0, ?Order $order = null): array
    {
        return [
            'id' => $bundle->getKey(),
            ...$bundle->only(['cutting_id', 'order_id', 'number', 'code', 'variant_key', 'quantity', 'ply_from', 'ply_to', 'shade', 'stage_id', 'version']),
            'label' => VariantKey::label($bundle->variant_key),
            'voided' => $bundle->voided_at !== null,
            'moved_at' => $bundle->moved_at?->toIso8601String(),
            'recut' => $recut,
            ...($order === null ? [] : ['order_number' => $order->number]),
        ];
    }

    /** @return array<string, mixed> */
    public function stageMove(StageMove $move): array
    {
        return [
            'id' => $move->getKey(),
            ...$move->only(['unit_id', 'order_id', 'stage_id', 'line_id', 'variant_key', 'good', 'rejects', 'skipped', 'hour', 'created_by', 'void_reason', 'version']),
            'label' => VariantKey::label($move->variant_key),
            'worked_on' => $move->worked_on->toDateString(),
            'created_at' => $move->created_at?->toIso8601String(),
            'voided_at' => $move->voided_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function bundleMove(BundleMove $move): array
    {
        return [
            'id' => $move->getKey(),
            ...$move->only(['bundle_id', 'order_id', 'stage_id', 'from_stage_id', 'line_id', 'good', 'rejects', 'stage_move_id', 'output_id', 'created_by']),
            'created_at' => $move->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function downtime(Downtime $downtime): array
    {
        return [
            'id' => $downtime->getKey(),
            ...$downtime->only(['unit_id', 'line_id', 'reason_id', 'minutes', 'machine_ref', 'note', 'created_by', 'void_reason', 'version']),
            'worked_on' => $downtime->worked_on->toDateString(),
            'started_at' => $downtime->started_at->toIso8601String(),
            'ended_at' => $downtime->ended_at?->toIso8601String(),
            'open' => $downtime->ended_at === null && $downtime->voided_at === null,
            'voided_at' => $downtime->voided_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function downtimeReason(DowntimeReason $reason): array
    {
        return [
            'id' => $reason->getKey(), 'code' => $reason->code, 'name' => $reason->textIn('name'), 'names' => $reason->texts('name'),
            'category' => $reason->category, 'is_active' => $reason->is_active, 'sort_order' => $reason->sort_order, 'version' => $reason->version,
        ];
    }

    /** @return array<string, mixed> */
    public function recut(Recut $recut): array
    {
        return [
            'id' => $recut->getKey(),
            ...$recut->only(['bundle_id', 'order_id', 'quantity', 'reason', 'created_by']),
            'cut_on' => $recut->cut_on->toDateString(),
        ];
    }

    /**
     * @param  array{shipped: int, drafts: int, ceiling: int, left: int}|null  $usage
     * @return array<string, mixed>
     */
    public function lc(LetterOfCredit $lc, ?array $usage = null): array
    {
        return [
            'id' => $lc->getKey(),
            ...$lc->only(['unit_id', 'buyer_id', 'number', 'issuing_bank', 'advising_bank', 'currency', 'amount_minor', 'tolerance_bp', 'partial_allowed', 'transshipment_allowed',
                'port_loading', 'port_discharge', 'payment_days', 'status', 'note', 'version']),
            'documents' => $lc->documents ?? [],
            'issued_on' => $lc->issued_on->toDateString(), 'latest_ship_on' => $lc->latest_ship_on->toDateString(), 'expires_on' => $lc->expires_on->toDateString(),
            'ceiling_minor' => $lc->ceiling(),
            ...($usage === null ? [] : ['usage' => $usage]),
        ];
    }

    /**
     * @param  Collection<int, BtbPurchaseOrder>|null  $orders
     * @return array<string, mixed>
     */
    public function btb(BackToBackLc $btb, ?Collection $orders = null): array
    {
        return [
            'id' => $btb->getKey(),
            ...$btb->only(['unit_id', 'lc_id', 'number', 'bank', 'supplier_id', 'currency', 'amount_minor', 'purpose', 'usance_days', 'status',
                'accepted_minor', 'paid_minor', 'note', 'version']),
            'opened_on' => $btb->opened_on->toDateString(), 'expires_on' => $btb->expires_on->toDateString(),
            'accepted_on' => $btb->accepted_on?->toDateString(), 'maturity_on' => $btb->maturity_on?->toDateString(), 'paid_on' => $btb->paid_on?->toDateString(),
            ...($orders === null ? [] : ['purchase_orders' => $orders->where('btb_lc_id', $btb->getKey())
                ->map(fn (BtbPurchaseOrder $po) => ['po_id' => $po->po_id, 'reference' => $po->reference])->values()->all()]),
        ];
    }

    /** @return array<string, mixed> */
    public function amendment(LcAmendment $amendment): array
    {
        return [
            'id' => $amendment->getKey(),
            ...$amendment->only(['lc_kind', 'lc_id', 'number', 'changes', 'reason', 'status', 'requested_by', 'decided_by', 'decision_note', 'version']),
            'asked_at' => $amendment->created_at?->toIso8601String(), 'decided_at' => $amendment->decided_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function exportDoc(ExportDoc $doc): array
    {
        return [
            'id' => $doc->getKey(),
            ...$doc->only(['unit_id', 'lc_id', 'number', 'currency', 'value_minor', 'status', 'bank_ref', 'buyer_waived', 'note', 'version']),
            'discrepancies' => $doc->discrepancies ?? [], 'bank_notes' => $doc->bank_notes ?? [],
            'submitted_on' => $doc->submitted_on?->toDateString(), 'accepted_on' => $doc->accepted_on?->toDateString(), 'due_on' => $doc->due_on?->toDateString(),
        ];
    }

    /**
     * @param  list<array{btb_lc_id: string, amount_minor: int}>  $btbs
     * @return array<string, mixed>
     */
    public function realisation(Realisation $real, array $btbs = [], bool $reversed = false): array
    {
        return [
            'id' => $real->getKey(),
            ...$real->only(['unit_id', 'export_doc_id', 'lc_id', 'reverses_id', 'currency', 'amount_minor', 'short_minor', 'short_reason', 'bank_charges_minor', 'btb_minor',
                'erq_minor', 'net_minor', 'rate_micro', 'own_currency', 'own_amount_minor', 'own_short_minor', 'own_charges_minor', 'own_erq_minor', 'own_fx_minor',
                'journal_id', 'bank_ref', 'note']),
            'received_on' => $real->received_on->toDateString(), 'receipts' => $real->receipts ?? [], 'btbs' => $btbs, 'reversed' => $reversed,
            'created_at' => $real->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<array{export_doc_id: string, base_minor: int}>  $docs
     * @return array<string, mixed>
     */
    public function incentiveClaim(IncentiveClaim $claim, array $docs = []): array
    {
        return [
            'id' => $claim->getKey(),
            ...$claim->only(['unit_id', 'number', 'currency', 'base_minor', 'percent_bp', 'claimed_minor', 'status', 'received_minor', 'bank_ref', 'reject_reason', 'note', 'version']),
            'filed_on' => $claim->filed_on->toDateString(), 'received_on' => $claim->received_on?->toDateString(), 'docs' => $docs,
        ];
    }

    /** @return array<string, mixed> */
    public function exportDocItem(ExportDocItem $item): array
    {
        return [
            'id' => $item->getKey(),
            ...$item->only(['document', 'required', 'ref_no', 'done', 'note', 'mime', 'size_bytes']),
            'issued_on' => $item->issued_on?->toDateString(), 'has_file' => $item->file_path !== null,
        ];
    }

    /** @return array<string, mixed> */
    public function permit(LcPermit $permit): array
    {
        return [
            'id' => $permit->getKey(),
            ...$permit->only(['lc_id', 'type', 'number', 'value_minor', 'note', 'mime', 'size_bytes']),
            'issued_on' => $permit->issued_on->toDateString(), 'has_file' => $permit->file_path !== null,
        ];
    }

    /**
     * @param  Collection<int, ShipmentCarton>|null  $cartons
     * @return array<string, mixed>
     */
    public function shipment(Shipment $shipment, ?Collection $cartons = null): array
    {
        return [
            'id' => $shipment->getKey(),
            ...$shipment->only(['unit_id', 'order_id', 'lc_id', 'number', 'mode', 'carrier', 'transport_ref', 'destination', 'export_permit_no', 'warehouse_id', 'currency', 'rate_micro', 'is_last',
                'status', 'pieces', 'value_minor', 'cost_minor', 'invoice_id', 'journal_id', 'note', 'created_by', 'version']),
            'ship_on' => $shipment->ship_on->toDateString(),
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'export_permit_on' => $shipment->export_permit_on?->toDateString(),
            'discrepancies' => $shipment->discrepancies ?? [],
            'exchange_rate' => Shipments::rateText($shipment->rate_micro),
            ...($cartons === null ? [] : ['cartons' => $cartons->map(fn (ShipmentCarton $carton) => [
                ...$carton->only(['packing_list_id', 'shares_carton', 'from_no', 'to_no', 'variant_key', 'pieces_each', 'net_grams_each', 'gross_grams_each', 'length_mm', 'width_mm', 'height_mm']),
                'cartons' => $carton->cartonCount(), 'pieces' => $carton->totalPieces(),
            ])->values()]),
        ];
    }

    /** @return array<string, mixed> */
    public function pieceTicket(PieceTicket $ticket): array
    {
        return [
            'id' => $ticket->getKey(),
            ...$ticket->only(['unit_id', 'employee_id', 'order_id', 'operation_id', 'operation_name', 'pieces', 'rate_minor', 'rate_per', 'amount_minor', 'currency', 'created_by', 'void_reason', 'version']),
            'worked_on' => $ticket->worked_on->toDateString(),
            'created_at' => $ticket->created_at?->toIso8601String(),
            'voided_at' => $ticket->voided_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function defectType(DefectType $type): array
    {
        return ['id' => $type->getKey(), 'code' => $type->code, 'name' => $type->textIn('name'), 'names' => $type->texts('name'), ...$type->only(['applies_to', 'severity', 'sort_order', 'is_active', 'version'])];
    }

    /**
     * @param  Collection<int, InspectionDefect>  $defects
     * @return array<string, mixed>
     */
    public function inspection(Inspection $inspection, Collection $defects): array
    {
        return [
            'id' => $inspection->getKey(),
            ...$inspection->only(['unit_id', 'order_id', 'line_id', 'stage_id', 'kind', 'hour', 'checked', 'defects', 'criticals', 'majors', 'minors', 'lot_size', 'aql', 'accept', 'accept_minor', 'result', 'note', 'created_by', 'void_reason', 'version']),
            'inspected_on' => $inspection->inspected_on->toDateString(),
            'dhu_bp' => Quality::dhuBp($inspection->defects, $inspection->checked),
            'created_at' => $inspection->created_at?->toIso8601String(),
            'voided_at' => $inspection->voided_at?->toIso8601String(),
            'by_type' => $defects->map(fn (InspectionDefect $defect) => $defect->only(['defect_type_id', 'count']))->values(),
        ];
    }

    /**
     * @param  Collection<int, InlineDefect>  $defects
     * @return array<string, mixed>
     */
    public function inlineCheck(InlineCheck $check, Collection $defects): array
    {
        return [
            'id' => $check->getKey(),
            ...$check->only(['unit_id', 'line_id', 'order_id', 'operation_id', 'employee_id', 'round', 'checked', 'defects', 'colour', 'note', 'created_by', 'void_reason', 'version']),
            'checked_on' => $check->checked_on->toDateString(),
            'created_at' => $check->created_at?->toIso8601String(),
            'voided_at' => $check->voided_at?->toIso8601String(),
            'by_type' => $defects->map(fn (InlineDefect $defect) => $defect->only(['defect_type_id', 'count']))->values(),
        ];
    }

    /**
     * @param  array<string, string>  $names  User names by id.
     * @return array<string, mixed>
     */
    public function capa(Capa $capa, array $names, bool $overdue): array
    {
        return [
            'id' => $capa->getKey(),
            ...$capa->only(['unit_id', 'number', 'source_kind', 'source_id', 'title', 'problem', 'root_cause', 'corrective', 'preventive', 'owner_id', 'status',
                'done_by', 'closed_by', 'close_note', 'cancel_reason', 'created_by', 'version']),
            'owner_name' => $names[$capa->owner_id] ?? null,
            'created_by_name' => $names[$capa->created_by] ?? null,
            'done_by_name' => $capa->done_by ? ($names[$capa->done_by] ?? null) : null,
            'closed_by_name' => $capa->closed_by ? ($names[$capa->closed_by] ?? null) : null,
            'due_on' => $capa->due_on->toDateString(),
            'overdue' => $overdue,
            'done_at' => $capa->done_at?->toIso8601String(),
            'closed_at' => $capa->closed_at?->toIso8601String(),
            'created_at' => $capa->created_at?->toIso8601String(),
        ];
    }

    /**
     * An incoming inspection; with its rolls and defects when given (the detail).
     *
     * @param  array<string, array<string, mixed>>  $items  Inventory items by id.
     * @param  array<string, array<string, mixed>>  $suppliers  Vendors by id.
     * @param  Collection<int, IncomingRoll>|null  $rolls
     * @param  Collection<int, IncomingDefect>|null  $defects
     * @return array<string, mixed>
     */
    public function incoming(IncomingInspection $inspection, array $items, array $suppliers, ?Collection $rolls = null, ?Collection $defects = null): array
    {
        $item = $items[$inspection->item_id] ?? null;
        $supplier = $inspection->supplier_party_id !== null ? ($suppliers[$inspection->supplier_party_id] ?? null) : null;
        $shown = [
            'id' => $inspection->getKey(),
            ...$inspection->only(['number', 'unit_id', 'item_id', 'supplier_party_id', 'receipt_id', 'receipt_number', 'lot_no', 'method', 'basis', 'lot_size', 'sample',
                'aql', 'accept', 'points_max', 'defects', 'points', 'points_per_100_bp', 'result', 'decision', 'decision_note', 'decided_by', 'note', 'created_by',
                'void_reason', 'version']),
            'item' => $item === null ? null : ['id' => $item['id'], 'sku' => $item['sku'], 'name' => $item['name']],
            'supplier' => $supplier === null ? null : ['id' => $supplier['id'], 'name' => $supplier['name']],
            'inspected_on' => $inspection->inspected_on->toDateString(),
            'decided_at' => $inspection->decided_at?->toIso8601String(),
            'created_at' => $inspection->created_at?->toIso8601String(),
            'voided_at' => $inspection->voided_at?->toIso8601String(),
        ];
        if ($rolls !== null && $defects !== null) {
            $byRoll = $defects->groupBy(fn (IncomingDefect $defect) => $defect->roll_id ?? '');
            $shown['rolls'] = $rolls->map(fn (IncomingRoll $roll) => [
                'id' => $roll->getKey(),
                ...$roll->only(['position', 'roll_no', 'shade', 'width_milli', 'length_milli', 'points', 'points_per_100_bp', 'result']),
                'by_type' => ($byRoll[$roll->getKey()] ?? collect())->map(fn (IncomingDefect $defect) => $defect->only(['defect_type_id', 'count', 'points']))->values(),
            ])->values();
            $shown['by_type'] = $defects->groupBy('defect_type_id')
                ->map(fn ($found, $typeId) => ['defect_type_id' => $typeId, 'count' => (int) $found->sum('count'), 'points' => $inspection->method === 'four_point' ? (int) $found->sum('points') : null])
                ->sortByDesc('count')->values();
        }

        return $shown;
    }

    /** @return array<string, mixed> */
    public function lineDay(LineDay $day): array
    {
        return ['id' => $day->getKey(), ...$day->only(['line_id', 'operators', 'helpers', 'minutes', 'note', 'version']), 'worked_on' => $day->worked_on->toDateString()];
    }

    /** @return array<string, mixed> */
    public function line(Line $line): array
    {
        return ['id' => $line->getKey(), ...$line->only(['unit_id', 'code', 'name', 'machines', 'is_active', 'version'])];
    }

    /**
     * @param  Collection<int, OutputLine>  $lines
     * @return array<string, mixed>
     */
    public function output(Output $output, Collection $lines): array
    {
        return [
            'id' => $output->getKey(),
            ...$output->only(['unit_id', 'line_id', 'order_id', 'hour', 'good', 'rejects', 'created_by', 'void_reason', 'version']),
            'worked_on' => $output->worked_on->toDateString(),
            'created_at' => $output->created_at?->toIso8601String(),
            'voided_at' => $output->voided_at?->toIso8601String(),
            'lines' => $lines->map(fn (OutputLine $line) => $line->only(['variant_key', 'good', 'rejects']))->values(),
        ];
    }

    /**
     * @param  Collection<int, ReceiptLine>  $lines
     * @return array<string, mixed>
     */
    public function receipt(Receipt $receipt, Collection $lines): array
    {
        return [
            'id' => $receipt->getKey(),
            ...$receipt->only(['order_id', 'warehouse_id', 'item_id', 'pieces', 'is_last', 'cost_minor', 'currency', 'journal_id', 'note', 'created_by']),
            'received_on' => $receipt->received_on->toDateString(),
            'lines' => $lines->map(fn (ReceiptLine $line) => $line->only(['variant_key', 'quantity']))->values(),
        ];
    }

    /**
     * @param  Collection<int, Attribute>  $attributes
     * @return array<string, mixed>
     */
    public function attributeSet(AttributeSet $set, Collection $attributes): array
    {
        return [
            'id' => $set->getKey(), 'code' => $set->code, 'name' => $set->textIn('name'), 'names' => $set->texts('name'), 'is_active' => $set->is_active, 'version' => $set->version,
            'attributes' => $attributes->map(fn (Attribute $attribute) => [
                'code' => $attribute->code, 'name' => $attribute->textIn('name'), 'names' => $attribute->texts('name'), 'suggestions' => $attribute->suggestions ?? [],
            ])->values(),
        ];
    }

    /**
     * @param  Collection<int, Stage>  $stages
     * @return array<string, mixed>
     */
    public function stageTemplate(StageTemplate $template, Collection $stages): array
    {
        return [
            'id' => $template->getKey(), 'code' => $template->code, 'name' => $template->textIn('name'), 'names' => $template->texts('name'),
            'is_active' => $template->is_active, 'version' => $template->version,
            'stages' => $stages->map(fn (Stage $stage) => [
                'id' => $stage->getKey(), 'code' => $stage->code, 'name' => $stage->textIn('name'), 'names' => $stage->texts('name'), 'counts_as' => $stage->counts_as, 'is_qc_point' => $stage->is_qc_point,
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function field(Field $field): array
    {
        return [
            'id' => $field->getKey(), 'entity' => $field->entity, 'key' => $field->key, 'label' => $field->textIn('label'), 'labels' => $field->texts('label'),
            'type' => $field->type, 'options' => array_map(fn (array $option) => ['value' => $option['value'], 'label' => $option['label'][app()->getLocale()] ?? $option['label']['en'] ?? $option['value'], 'labels' => $option['label'] ?? []], $field->options ?? []),
            'is_required' => $field->is_required, 'on_print' => $field->on_print, 'sort_order' => $field->sort_order, 'is_active' => $field->is_active, 'version' => $field->version,
        ];
    }
}
