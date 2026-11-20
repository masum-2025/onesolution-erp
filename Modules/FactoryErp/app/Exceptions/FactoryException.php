<?php

namespace Modules\FactoryErp\Exceptions;

use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Exceptions\TenancyException;
use Illuminate\Support\Number;
use Modules\FactoryErp\Support\VariantKey;

/**
 * Factory errors: a translated message (factory_erp::factory.errors.*) that
 * says what to do next, and a stable code.
 */
class FactoryException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'factory_erp::factory.errors.'.$this->errorCode;
    }

    public static function notCompanyUnit(): self
    {
        return new self('not_company_unit', 422);
    }

    public static function notFound(string $what): self
    {
        return new self("{$what}_not_found", 404);
    }

    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    /** The company has no currency set (money fields need one). */
    public static function noCurrency(): self
    {
        return new self('no_currency', 422);
    }

    public static function wrongStatus(): self
    {
        return new self('wrong_status', 409);
    }

    /** A size or colour taken out of a style while orders still use it. */
    public static function inUse(string $what): self
    {
        return new self("{$what}_in_use", 409, ['what' => $what]);
    }

    /** Buyers come from CRM: it must be on and the contact one of its buyers. */
    public static function notABuyer(): self
    {
        return new self('not_a_buyer', 422, [], ['field' => 'buyer_id']);
    }

    /** An order line names a size or colour the style does not have. */
    /** A value of a style's attribute that an order still has pieces in. */
    public static function valueInUse(string $value): self
    {
        return new self('variant_in_use', 409, ['value' => $value], ['field' => 'variant_values']);
    }

    public static function notInStyle(string $value): self
    {
        return new self('not_in_style', 422, ['value' => $value], ['field' => 'lines']);
    }

    /** An order is confirmed only with pieces in it. */
    public static function noPieces(): self
    {
        return new self('no_pieces', 422, [], ['field' => 'lines']);
    }

    /** Materials go to an order only if its style's bill of materials has them. */
    public static function notInBom(string $field = 'lines'): self
    {
        return new self('not_in_bom', 422, [], ['field' => $field]);
    }

    /**
     * More than the order needs: refused (rule factory_erp.over_issue = block),
     * or asked again (warn) until the person says so (allow_over).
     *
     * @param  list<array{item_id: string, need_milli: int, issued_milli: int, quantity_milli: int}>  $items
     */
    public static function overIssue(array $items, bool $blocked): self
    {
        return new self($blocked ? 'over_issue_blocked' : 'over_issue', 422, [], ['items' => $items]);
    }

    /** A return of more than the order still holds of an item. */
    public static function tooMuchBack(): self
    {
        return new self('too_much_back', 422, [], ['field' => 'lines']);
    }

    /** More pieces cut of a variant than ordered plus the allowance (rule factory_erp.over_cut_bp). */
    public static function overCut(string $variantKey, int $allowed): self
    {
        return new self('over_cut', 422, ['variant' => self::variant($variantKey), 'allowed' => Number::format($allowed, locale: app()->getLocale())],
            ['field' => 'lines', 'variant_key' => $variantKey, 'allowed' => $allowed]);
    }

    /** A day after today at the company. */
    public static function futureDate(string $field): self
    {
        return new self('future_date', 422, [], ['field' => $field]);
    }

    /** A BOM line names something that is not an active Inventory item. */
    public static function notAnItem(string $field = 'lines'): self
    {
        return new self('not_an_item', 422, [], ['field' => $field]);
    }

    /** Finished pieces need the style's finished item (an Inventory item that keeps stock). */
    public static function noFinishedItem(): self
    {
        return new self('no_finished_item', 422, [], ['field' => 'finished_item_id']);
    }

    /** More good pieces sewn than cut, or received than sewn, of a variant. */
    public static function overStage(string $stage, string $variantKey, int $left): self
    {
        return new self("over_{$stage}", 422, ['variant' => self::variant($variantKey), 'left' => Number::format(max(0, $left), locale: app()->getLocale())],
            ['field' => 'lines', 'variant_key' => $variantKey, 'left' => max(0, $left)]);
    }

    /** A variant as people read it ("M / Navy"); the product itself when it has no attributes. */
    private static function variant(string $key): string
    {
        $label = VariantKey::label($key);

        return $label !== '' ? $label : __('factory_erp::factory.words.this_product');
    }

    /** The order's last final inspection did not pass (or there is none) where the company needs one to ship. */
    public static function finalNotPassed(): self
    {
        return new self('final_not_passed', 409);
    }

    /** Cartons numbered backwards, or a run overlapping another of the shipment. */
    public static function cartonRun(int $from, int $to): self
    {
        return new self('carton_run', 422, ['from' => Number::format($from, locale: app()->getLocale()), 'to' => Number::format($to, locale: app()->getLocale())], ['field' => 'cartons']);
    }

    /** An order not the L/C's buyer's, not in its currency, or already under another L/C. */
    public static function lcNotForOrder(string $order): self
    {
        return new self('lc_not_for_order', 422, ['order' => $order], ['field' => 'order_ids']);
    }

    /**
     * A shipment that breaks its L/C's terms: refused (strict) or asked again until the person accepts them.
     *
     * @param  list<string>  $codes
     */
    public static function lcDiscrepancy(array $codes, bool $blocked): self
    {
        return new self($blocked ? 'lc_discrepancy_blocked' : 'lc_discrepancy', 422, [], ['discrepancies' => $codes]);
    }

    /** The country needs an export permit (EXP in Bangladesh) on the shipment before it ships. */
    public static function exportPermitNeeded(string $label): self
    {
        return new self('export_permit_needed', 422, ['permit' => $label], ['field' => 'export_permit_no']);
    }

    /** The buyer's currency is not the company's: the shipment needs an exchange rate. */
    public static function rateNeeded(): self
    {
        return new self('rate_needed', 422, [], ['field' => 'exchange_rate']);
    }

    /** Piece tickets are for HRM's employees: HRM must be on. */
    public static function needsHrm(): self
    {
        return new self('needs_hrm', 409);
    }

    /** The month's payroll is approved: its piece tickets no longer change. */
    public static function monthLocked(): self
    {
        return new self('month_locked', 409);
    }

    /** Nobody writes their own piece ticket unless the company allows it. */
    public static function ownTicket(): self
    {
        return new self('own_ticket', 403);
    }

    /** The operation has no piece rate yet (a manager sets it in the operation bulletin). */
    public static function noRate(): self
    {
        return new self('no_rate', 422, [], ['field' => 'operation_id']);
    }

    /** More pieces of an operation than were cut, all operators together. */
    public static function overOperation(string $operation, int $left): self
    {
        return new self('over_operation', 422, ['operation' => $operation, 'left' => Number::format(max(0, $left), locale: app()->getLocale())], ['field' => 'pieces', 'left' => max(0, $left)]);
    }

    /** A sewing line that is not this factory's, or switched off. */
    public static function lineOff(): self
    {
        return new self('line_off', 422, [], ['field' => 'line_id']);
    }

    /** An hour is given where the company writes output a day at a time, or none where it writes by the hour. */
    public static function hourRule(bool $needed): self
    {
        return new self($needed ? 'hour_needed' : 'hour_not_used', 422, [], ['field' => 'hour']);
    }

    /** Two markers of one order with the same code. */
    public static function markerCodeTaken(): self
    {
        return new self('marker_code_taken', 422, [], ['field' => 'code']);
    }

    /** A marker ratio for a variant the order has no pieces of. */
    public static function notInOrder(string $variantKey): self
    {
        return new self('not_in_order', 422, ['variant' => self::variant($variantKey)], ['field' => 'ratios', 'variant_key' => $variantKey]);
    }

    /** A lay on a retired marker (or one of another order). */
    public static function markerRetired(): self
    {
        return new self('marker_retired', 409, [], ['field' => 'marker_id']);
    }

    /** The rolls of a lay must add up to its plies. */
    public static function rollPlies(int $plies, int $rolls): self
    {
        return new self('roll_plies', 422, ['plies' => Number::format($plies, locale: app()->getLocale()), 'rolls' => Number::format($rolls, locale: app()->getLocale())],
            ['field' => 'rolls', 'plies' => $plies, 'roll_plies' => $rolls]);
    }

    /** More pieces cut again than the bundle holds. */
    public static function recutTooMany(int $most): self
    {
        return new self('recut_too_many', 422, ['most' => Number::format($most, locale: app()->getLocale())], ['field' => 'quantity', 'most' => $most]);
    }

    /** The order's style has no stages (pick a stage template on the style). */
    public static function noStages(): self
    {
        return new self('no_stages', 422, [], ['field' => 'stage_id']);
    }

    /** Pieces of a stage that another step writes (cut = lays, sew = output, receive = receipts). */
    public static function stageCountsElsewhere(string $countsAs): self
    {
        return new self('stage_counts_elsewhere', 422, ['step' => __("factory_erp::factory.counts_as.{$countsAs}")], ['field' => 'stage_id', 'counts_as' => $countsAs]);
    }

    /** More pieces through a stage than came to it from the stage before. */
    public static function overStageMove(string $stage, string $variantKey, int $left): self
    {
        return new self('over_stage_move', 422, ['stage' => $stage, 'variant' => self::variant($variantKey), 'left' => Number::format(max(0, $left), locale: app()->getLocale())],
            ['field' => 'lines', 'variant_key' => $variantKey, 'left' => max(0, $left)]);
    }

    /** A voided bundle (its lay was voided or bundled again). */
    public static function bundleVoided(): self
    {
        return new self('bundle_voided', 409, [], ['field' => 'code']);
    }

    /** A bundle scanned again at a stage it passed, or at one before it. */
    public static function bundlePassed(string $stage): self
    {
        return new self('bundle_passed', 409, ['stage' => $stage], ['field' => 'stage_id']);
    }

    /** A bundle scanned at a later stage where stages go one by one (rule factory_erp.bundle_stage_order). */
    public static function bundleSkips(string $next): self
    {
        return new self('bundle_skips', 409, ['stage' => $next], ['field' => 'stage_id']);
    }

    /** A stage a bundle cannot be scanned at (cutting made the bundle). */
    public static function notScannable(): self
    {
        return new self('stage_not_scannable', 422, [], ['field' => 'stage_id']);
    }

    /** More rejects than the bundle holds. */
    public static function bundleRejects(int $most): self
    {
        return new self('bundle_rejects', 422, ['most' => Number::format($most, locale: app()->getLocale())], ['field' => 'rejects', 'most' => $most]);
    }

    /** A line is needed to write sewing output from a bundle. */
    public static function lineNeeded(): self
    {
        return new self('line_needed', 422, [], ['field' => 'line_id']);
    }

    /** A downtime reason that is switched off or not this company's. */
    public static function reasonOff(): self
    {
        return new self('reason_off', 422, [], ['field' => 'reason_id']);
    }

    /** Downtime that ends before it starts, or starts or ends in the future. */
    public static function downtimeTimes(): self
    {
        return new self('downtime_times', 422, [], ['field' => 'ended_at']);
    }

    /** The line is already down (end that downtime first). */
    public static function lineAlreadyDown(): self
    {
        return new self('line_already_down', 409, [], ['field' => 'line_id']);
    }

    /** A job order's vendor must be one of Accounting's vendors of the company, in use. */
    public static function notAVendor(): self
    {
        return new self('not_a_vendor', 422, [], ['field' => 'vendor_party_id']);
    }

    /** More pieces sent to a vendor than wait at the stage (and are not out already). */
    public static function overJobSend(string $variantKey, int $left): self
    {
        return new self('over_job_send', 422, ['variant' => self::variant($variantKey), 'left' => Number::format(max(0, $left), locale: app()->getLocale())],
            ['field' => 'lines', 'variant_key' => $variantKey, 'left' => max(0, $left)]);
    }

    /** More pieces back from a vendor than are out with it. */
    public static function overJobReceive(string $variantKey, int $left): self
    {
        return new self('over_job_receive', 422, ['variant' => self::variant($variantKey), 'left' => Number::format(max(0, $left), locale: app()->getLocale())],
            ['field' => 'lines', 'variant_key' => $variantKey, 'left' => max(0, $left)]);
    }

    /** Pieces are still out with the vendor (close after they are back, or void the sending). */
    public static function jobPiecesOut(int $pieces): self
    {
        return new self('job_pieces_out', 409, ['pieces' => Number::format($pieces, locale: app()->getLocale())], ['pieces' => $pieces]);
    }

    /** A sending whose pieces already came back cannot be voided. */
    public static function jobPiecesBack(): self
    {
        return new self('job_pieces_back', 409);
    }

    /** A job order is billed once, after it is closed, with good pieces back. */
    public static function jobNotBillable(): self
    {
        return new self('job_not_billable', 409);
    }

    /** Accounting cannot take a bill now (off or not set up). */
    public static function billsUnavailable(): self
    {
        return new self('bills_unavailable', 409);
    }

    /** Two downtime reasons with the same code. */
    public static function reasonCodeTaken(): self
    {
        return new self('reason_code_taken', 422, [], ['field' => 'code']);
    }

    /** An incoming inspection's supplier must be a vendor of this company in use. */
    public static function notASupplier(): self
    {
        return new self('not_a_supplier', 422, [], ['field' => 'supplier_party_id']);
    }

    /** The item checked is not on the goods receipt picked. */
    public static function itemNotOnReceipt(): self
    {
        return new self('item_not_on_receipt', 422, [], ['field' => 'item_id']);
    }

    /** A lot of 4-point rolls cannot be smaller than the rolls looked at. */
    public static function lotSmallerThanSample(int $sample): self
    {
        return new self('lot_smaller_than_sample', 422, ['sample' => $sample], ['field' => 'lot_size', 'sample' => $sample]);
    }

    /** Taking a failed lot (accept or use with deviation) needs factory_erp.manage. */
    public static function failedLotNeedsManager(): self
    {
        return new self('failed_lot_needs_manager', 403);
    }

    /** Rolls that failed incoming inspection (or are of a rejected lot) laid where the company blocks it. */
    /** A CAPA is closed by a manager who is not its owner (maker-checker). */
    public static function capaOwnerCannotClose(): self
    {
        return new self('capa_owner_cannot_close', 403);
    }

    /** The problem already has a CAPA that is not cancelled. */
    public static function capaExists(string $id, string $number): self
    {
        return new self('capa_exists', 409, ['number' => $number], ['capa_id' => $id]);
    }

    public static function failedRolls(array $rollNos): self
    {
        return new self('failed_rolls', 422, ['rolls' => implode(', ', $rollNos)], ['field' => 'rolls', 'rolls' => array_values($rollNos)]);
    }

    /** A packing list without a single carton. */
    public static function packingEmpty(): self
    {
        return new self('packing_empty', 422, extra: ['field' => 'lines']);
    }

    /** Only a confirmed or running order is packed. */
    public static function packingOrderStatus(): self
    {
        return new self('packing_order_status', 409);
    }

    /** A carton is packed only once its list is confirmed (not a draft, not shipped or cancelled). */
    public static function cartonNotPackable(string $status): self
    {
        return new self("carton_list_{$status}", 409, extra: ['status' => $status]);
    }

    /** A packing list that is not confirmed, of another order, or on another shipment. */
    public static function packingNotFree(string $number): self
    {
        return new self('packing_not_free', 409, ['number' => $number], ['field' => 'packing_list_ids']);
    }

    /** The company ships only from packing lists. */
    public static function shipNeedsPacking(): self
    {
        return new self('ship_needs_packing', 422, extra: ['field' => 'packing_list_ids']);
    }

    /** More pieces in a carton than its box takes. */
    public static function cartonTooFull(int $pieces, int $max): self
    {
        return new self('carton_too_full', 422, ['pieces' => Number::format($pieces, locale: app()->getLocale()), 'max' => Number::format($max, locale: app()->getLocale())], ['field' => 'carton_type_id']);
    }

    /** A BTB L/C is opened only against an open master L/C that has not expired. */
    public static function masterLcNotOpen(): self
    {
        return new self('master_lc_not_open', 409, [], ['field' => 'lc_id']);
    }

    /** A BTB L/C is in its master L/C's currency (its limit is a share of the master). */
    public static function btbCurrency(string $currency): self
    {
        return new self('btb_currency', 422, ['currency' => $currency], ['field' => 'currency']);
    }

    /** Open BTB L/Cs would pass the share of the master L/C allowed (rule factory_erp.btb_limit_percent). */
    public static function btbOverLimit(int $limit, int $total, string $currency, bool $blocked): self
    {
        $locale = app()->getLocale();

        return new self($blocked ? 'btb_over_limit_blocked' : 'btb_over_limit', 422,
            ['limit' => MoneyText::shown($limit, $currency, $locale), 'total' => MoneyText::shown($total, $currency, $locale)],
            ['field' => 'amount_minor', 'limit_minor' => $limit, 'total_minor' => $total]);
    }

    /** A BTB L/C's supplier is one of Accounting's vendors of the company. */
    public static function notABtbSupplier(): self
    {
        return new self('not_a_btb_supplier', 422, [], ['field' => 'supplier_id']);
    }

    /** Purchase orders are picked from Procurement only while it is on (else type the reference). */
    public static function procurementOff(): self
    {
        return new self('procurement_off', 422, [], ['field' => 'purchase_orders']);
    }

    /** A purchase order not found, not approved, of another supplier, or already on another BTB L/C. */
    public static function btbPurchaseOrder(string $number): self
    {
        return new self('btb_purchase_order', 422, ['number' => $number], ['field' => 'purchase_orders']);
    }

    /**
     * The company changes these terms only through an amendment (rule factory_erp.lc_amend_needs_approval).
     *
     * @param  list<string>  $fields
     */
    public static function needsAmendment(array $fields): self
    {
        return new self('lc_needs_amendment', 409, [], ['fields' => $fields]);
    }

    /** One amendment at a time per L/C: decide the waiting one first. */
    public static function amendmentPending(): self
    {
        return new self('amendment_pending', 409);
    }

    /** An amendment that changes nothing. */
    public static function amendmentNoChange(): self
    {
        return new self('amendment_no_change', 422, [], ['field' => 'changes']);
    }

    /** Maker-checker: the person who asked for an amendment does not approve it. */
    public static function ownAmendment(): self
    {
        return new self('own_amendment', 403);
    }

    /** An export document set needs at least one shipment before it goes to the bank. */
    public static function exportDocsEmpty(): self
    {
        return new self('export_docs_empty', 422, [], ['field' => 'shipment_ids']);
    }

    /**
     * Documents the L/C asks for that are not done yet (rule factory_erp.export_docs_complete_to_submit).
     *
     * @param  list<string>  $documents
     */
    public static function exportDocsIncomplete(array $documents): self
    {
        return new self('export_docs_incomplete', 422, ['count' => count($documents)], ['documents' => $documents]);
    }

    /** A shipment not shipped, not under this L/C, in another currency, or already in another document set. */
    public static function shipmentNotFree(string $number): self
    {
        return new self('shipment_not_free', 422, ['number' => $number], ['field' => 'shipment_ids']);
    }

    /** Paid + short would pass what is left of the set's value. */
    public static function realisationOver(int $left, string $currency): self
    {
        return new self('realisation_over', 422, ['left' => MoneyText::shown($left, $currency, app()->getLocale())], ['field' => 'amount_minor', 'left_minor' => $left]);
    }

    /** A BTB L/C paid from proceeds must be accepted (not open, paid, closed or cancelled). */
    public static function btbNotPayable(string $number): self
    {
        return new self('btb_not_payable', 422, ['number' => $number], ['field' => 'btbs']);
    }

    /** A BTB L/C closed since the realisation paid it: its payment cannot be taken back. */
    public static function btbNotUnpaid(string $number): self
    {
        return new self('btb_not_unpaid', 409, ['number' => $number]);
    }

    /**
     * The buyer's invoices for these shipments are still drafts in Accounting.
     *
     * @param  list<string>  $shipments
     */
    public static function invoicesNotPosted(array $shipments): self
    {
        return new self('invoices_not_posted', 422, ['shipments' => implode(', ', $shipments)], ['shipments' => $shipments]);
    }

    /** A receipt of this realisation waits for approval in Accounting. */
    public static function receiptPending(): self
    {
        return new self('receipt_pending', 409);
    }

    /** The set is on a cash incentive claim that is not rejected. */
    public static function realisationClaimed(string $number): self
    {
        return new self('realisation_claimed', 409, ['number' => $number]);
    }

    /** No cash incentive percent set for the company (rule factory_erp.cash_incentive_percent). */
    public static function incentiveOff(): self
    {
        return new self('incentive_off', 422);
    }

    /** A set not realised, at another unit, or already on a live claim. */
    public static function exportDocNotClaimable(string $number): self
    {
        return new self('export_doc_not_claimable', 422, ['number' => $number], ['field' => 'export_doc_ids']);
    }

    /** The L/C's terms changed after the amendment was asked for. */
    public static function amendmentStale(): self
    {
        return new self('amendment_stale', 409);
    }
}
