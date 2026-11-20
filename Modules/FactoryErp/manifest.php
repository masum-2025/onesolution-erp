<?php

/*
| Module manifest: read by App\Platform\Modules\ModuleRegistry.
| Business numbers never live here; they are rules.
*/

use Modules\FactoryErp\Dashboard\FactoryWidgets;
use Modules\FactoryErp\Dashboard\LcWidgets;
use Modules\FactoryErp\Dashboard\LineEfficiency;
use Modules\FactoryErp\Dashboard\LineOutput;
use Modules\FactoryErp\Dashboard\QualityToday;
use Modules\FactoryErp\Dashboard\ShippingSoon;
use Modules\FactoryErp\Dashboard\TodayOutput;
use Modules\FactoryErp\Dashboard\CapaOverdue;
use Modules\FactoryErp\Dashboard\WorkInProgress;
use Modules\FactoryErp\Offline\BundleMoveSync;
use Modules\FactoryErp\Offline\DowntimeSync;
use Modules\FactoryErp\Offline\IncomingSync;
use Modules\FactoryErp\Offline\InlineCheckSync;
use Modules\FactoryErp\Offline\OutputSync;
use Modules\FactoryErp\Offline\StageMoveSync;

return [
    'key' => 'factory_erp',
    'name' => 'factory_erp::module.name',
    'description' => 'factory_erp::module.description',
    'version' => '1.13.0',
    'category' => 'business',
    // Materials come from Inventory (its Stock service), buyers are CRM organization
    // contacts (its Organizations service); materials on the floor post to Accounting
    // as work in progress (its Ledger).
    'requires' => ['inventory', 'accounting', 'crm'],
    'sectors' => ['factory'],
    'plans' => ['*'],
    'permissions' => ['factory_erp.view', 'factory_erp.merchandise', 'factory_erp.issue', 'factory_erp.produce', 'factory_erp.qc', 'factory_erp.subcontract', 'factory_erp.manage'],
    'rules' => [
        [
            'key' => 'factory_erp.consumption_basis',
            'type' => 'enum',
            // Garments write consumption per dozen; kept per style when it is made.
            'schema' => ['enum' => ['dozen', 'piece']],
            'default' => 'dozen',
            'label' => 'factory_erp::rules.consumption_basis.label',
            'description' => 'factory_erp::rules.consumption_basis.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'materials',
            'sort_order' => 10,
        ],
        [
            'key' => 'factory_erp.default_wastage_bp',
            'type' => 'integer',
            // Wastage a new BOM line starts with, in basis points (500 = 5%).
            'schema' => ['minimum' => 0, 'maximum' => 5000],
            'default' => 500,
            'label' => 'factory_erp::rules.default_wastage_bp.label',
            'description' => 'factory_erp::rules.default_wastage_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'materials',
            'sort_order' => 20,
        ],
        [
            'key' => 'factory_erp.order_currency',
            'type' => 'string',
            // Export orders are priced in the buyer's currency.
            'schema' => ['pattern' => '^[A-Z]{3}$'],
            'default' => 'USD',
            'label' => 'factory_erp::rules.order_currency.label',
            'description' => 'factory_erp::rules.order_currency.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'country_specific' => true,
            'category' => 'orders',
            'sort_order' => 30,
        ],
        [
            'key' => 'factory_erp.order_number_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Z0-9]{1,8}$'],
            'default' => 'FO',
            'label' => 'factory_erp::rules.order_number_prefix.label',
            'description' => 'factory_erp::rules.order_number_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'orders',
            'sort_order' => 40,
        ],
        [
            'key' => 'factory_erp.ship_warning_days',
            'type' => 'integer',
            // Orders shipping within this many days show on the home and, not started yet, in the bell.
            'schema' => ['minimum' => 1, 'maximum' => 120],
            'default' => 30,
            'label' => 'factory_erp::rules.ship_warning_days.label',
            'description' => 'factory_erp::rules.ship_warning_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'orders',
            'sort_order' => 50,
        ],
        [
            'key' => 'factory_erp.over_issue',
            'type' => 'enum',
            // More material to an order than its bill of materials needs: asked again (warn) or refused (block).
            'schema' => ['enum' => ['warn', 'block']],
            'default' => 'warn',
            'label' => 'factory_erp::rules.over_issue.label',
            'description' => 'factory_erp::rules.over_issue.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 60,
        ],
        [
            'key' => 'factory_erp.over_cut_bp',
            'type' => 'integer',
            // Pieces cut above the order per size and colour, in basis points (300 = 3%).
            'schema' => ['minimum' => 0, 'maximum' => 2000],
            'default' => 300,
            'label' => 'factory_erp::rules.over_cut_bp.label',
            'description' => 'factory_erp::rules.over_cut_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 70,
        ],
        [
            'key' => 'factory_erp.bundle_size',
            'type' => 'integer',
            // Most pieces tied in one bundle when a lay is cut (the cutting master may ask for another size).
            'schema' => ['minimum' => 1, 'maximum' => 1000],
            'default' => 20,
            'label' => 'factory_erp::rules.bundle_size.label',
            'description' => 'factory_erp::rules.bundle_size.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 71,
        ],
        [
            'key' => 'factory_erp.bundle_code_prefix',
            'type' => 'string',
            // Start of a bundle's scan code, then the order number and the bundle number.
            'schema' => ['pattern' => '^[A-Z0-9\-]{0,8}$'],
            'default' => 'B-',
            'label' => 'factory_erp::rules.bundle_code_prefix.label',
            'description' => 'factory_erp::rules.bundle_code_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'floor',
            'sort_order' => 72,
        ],
        [
            'key' => 'factory_erp.lay_end_allowance_bp',
            'type' => 'integer',
            // Material lost at the ends of each ply, in basis points of the marker length (100 = 1%).
            'schema' => ['minimum' => 0, 'maximum' => 2000],
            'default' => 100,
            'label' => 'factory_erp::rules.lay_end_allowance_bp.label',
            'description' => 'factory_erp::rules.lay_end_allowance_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 73,
        ],
        [
            'key' => 'factory_erp.marker_efficiency_warn_bp',
            'type' => 'integer',
            // A marker using less of the material than this is shown as wasteful (8000 = 80%).
            'schema' => ['minimum' => 0, 'maximum' => 10000],
            'default' => 8000,
            'label' => 'factory_erp::rules.marker_efficiency_warn_bp.label',
            'description' => 'factory_erp::rules.marker_efficiency_warn_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 74,
        ],
        [
            'key' => 'factory_erp.fabric_variance_warn_bp',
            'type' => 'integer',
            // Material used above what the marker lays should use, flagged above this (300 = 3%).
            'schema' => ['minimum' => 0, 'maximum' => 5000],
            'default' => 300,
            'label' => 'factory_erp::rules.fabric_variance_warn_bp.label',
            'description' => 'factory_erp::rules.fabric_variance_warn_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 75,
        ],
        [
            'key' => 'factory_erp.bundle_stage_order',
            'type' => 'enum',
            // Bundles go through the stages one by one (strict), or may skip a stage (free).
            'schema' => ['enum' => ['strict', 'free']],
            'default' => 'strict',
            'label' => 'factory_erp::rules.bundle_stage_order.label',
            'description' => 'factory_erp::rules.bundle_stage_order.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 76,
        ],
        [
            'key' => 'factory_erp.wip_idle_warn_days',
            'type' => 'integer',
            // A bundle lying at a stage longer than this many days is shown as idle.
            'schema' => ['minimum' => 1, 'maximum' => 60],
            'default' => 3,
            'label' => 'factory_erp::rules.wip_idle_warn_days.label',
            'description' => 'factory_erp::rules.wip_idle_warn_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 77,
        ],
        [
            'key' => 'factory_erp.job_order_prefix',
            'type' => 'string',
            // Start of a job order's number, then the year and a running number (JO gives JO-2026-00001).
            'schema' => ['pattern' => '^[A-Z0-9]{1,8}$'],
            'default' => 'JO',
            'label' => 'factory_erp::rules.job_order_prefix.label',
            'description' => 'factory_erp::rules.job_order_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'floor',
            'sort_order' => 78,
        ],
        [
            'key' => 'factory_erp.job_overdue_warn_days',
            'type' => 'integer',
            // An open job order due within this many days (or past due) is flagged.
            'schema' => ['minimum' => 0, 'maximum' => 60],
            'default' => 2,
            'label' => 'factory_erp::rules.job_overdue_warn_days.label',
            'description' => 'factory_erp::rules.job_overdue_warn_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 79,
        ],
        [
            'key' => 'factory_erp.job_reject_deduct',
            'type' => 'boolean',
            // Pieces a vendor spoiled are not paid (true) or paid like good ones (false).
            'default' => true,
            'label' => 'factory_erp::rules.job_reject_deduct.label',
            'description' => 'factory_erp::rules.job_reject_deduct.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'floor',
            'sort_order' => 79,
        ],
        [
            'key' => 'factory_erp.output_by',
            'type' => 'enum',
            // Sewing lines write what they made every hour, or once a day.
            'schema' => ['enum' => ['hour', 'day']],
            'default' => 'hour',
            'label' => 'factory_erp::rules.output_by.label',
            'description' => 'factory_erp::rules.output_by.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 80,
        ],
        [
            'key' => 'factory_erp.reject_warn_bp',
            'type' => 'integer',
            // A line's rejects today at or above this share of what it made ring the bell (500 = 5%).
            'schema' => ['minimum' => 1, 'maximum' => 10000],
            'default' => 500,
            'label' => 'factory_erp::rules.reject_warn_bp.label',
            'description' => 'factory_erp::rules.reject_warn_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'floor',
            'sort_order' => 90,
        ],
        [
            'key' => 'factory_erp.shift_minutes',
            'type' => 'integer',
            // Minutes a line works in a day unless its supervisor writes otherwise.
            'schema' => ['minimum' => 60, 'maximum' => 1440],
            'default' => 480,
            'label' => 'factory_erp::rules.shift_minutes.label',
            'description' => 'factory_erp::rules.shift_minutes.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'country_specific' => true,
            'category' => 'efficiency',
            'sort_order' => 100,
        ],
        [
            'key' => 'factory_erp.target_efficiency_bp',
            'type' => 'integer',
            // The efficiency an hour's target is set at (6000 = 60%).
            'schema' => ['minimum' => 1000, 'maximum' => 10000],
            'default' => 6000,
            'label' => 'factory_erp::rules.target_efficiency_bp.label',
            'description' => 'factory_erp::rules.target_efficiency_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'efficiency',
            'sort_order' => 110,
        ],
        [
            'key' => 'factory_erp.efficiency_counts_helpers',
            'type' => 'boolean',
            // Whether helpers' minutes count as available minutes besides operators'.
            'default' => false,
            'label' => 'factory_erp::rules.efficiency_counts_helpers.label',
            'description' => 'factory_erp::rules.efficiency_counts_helpers.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'efficiency',
            'sort_order' => 120,
        ],
        [
            'key' => 'factory_erp.final_aql',
            'type' => 'enum',
            // The AQL of final inspections (columns of database/data/aql.php); buyers name it in their orders.
            'schema' => ['enum' => ['2.5', '4.0']],
            'default' => '2.5',
            'label' => 'factory_erp::rules.final_aql.label',
            'description' => 'factory_erp::rules.final_aql.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 130,
        ],
        [
            'key' => 'factory_erp.ship_needs_final_pass',
            'type' => 'boolean',
            // An order ships only after its last final inspection passed.
            'default' => true,
            'label' => 'factory_erp::rules.ship_needs_final_pass.label',
            'description' => 'factory_erp::rules.ship_needs_final_pass.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'quality',
            'sort_order' => 140,
        ],
        [
            'key' => 'factory_erp.final_aql_minor',
            'type' => 'enum',
            // The AQL for minor defects of a final inspection (majors use final_aql; one critical fails it).
            'schema' => ['enum' => ['2.5', '4.0']],
            'default' => '4.0',
            'label' => 'factory_erp::rules.final_aql_minor.label',
            'description' => 'factory_erp::rules.final_aql_minor.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 131,
        ],
        [
            'key' => 'factory_erp.inline_sample_size',
            'type' => 'integer',
            // Pieces an inline check looks at per operator in one round (7 is common).
            'schema' => ['minimum' => 1, 'maximum' => 100],
            'default' => 7,
            'label' => 'factory_erp::rules.inline_sample_size.label',
            'description' => 'factory_erp::rules.inline_sample_size.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 148,
        ],
        [
            'key' => 'factory_erp.inline_yellow_at',
            'type' => 'integer',
            // An inline round with this many defects or more is yellow.
            'schema' => ['minimum' => 1, 'maximum' => 100],
            'default' => 1,
            'label' => 'factory_erp::rules.inline_yellow_at.label',
            'description' => 'factory_erp::rules.inline_yellow_at.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 149,
        ],
        [
            'key' => 'factory_erp.inline_red_at',
            'type' => 'integer',
            // An inline round with this many defects or more is red (at least yellow's number, else yellow never shows).
            'schema' => ['minimum' => 1, 'maximum' => 100],
            'default' => 2,
            'label' => 'factory_erp::rules.inline_red_at.label',
            'description' => 'factory_erp::rules.inline_red_at.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 149,
        ],
        [
            'key' => 'factory_erp.incoming_prefix',
            'type' => 'string',
            // Start of an incoming inspection's number, then the year and a running number (IQC gives IQC-2026-00001).
            'schema' => ['pattern' => '^[A-Z0-9]{1,8}$'],
            'default' => 'IQC',
            'label' => 'factory_erp::rules.incoming_prefix.label',
            'description' => 'factory_erp::rules.incoming_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'quality',
            'sort_order' => 141,
        ],
        [
            'key' => 'factory_erp.fabric_points_basis',
            'type' => 'enum',
            // 4-point: points per 100 square yards (width in inches, length in yards) or per 100 m² (width in cm, length in metres).
            'schema' => ['enum' => ['sq_yd', 'sq_m']],
            'default' => 'sq_yd',
            'label' => 'factory_erp::rules.fabric_points_basis.label',
            'description' => 'factory_erp::rules.fabric_points_basis.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'quality',
            'sort_order' => 142,
        ],
        [
            'key' => 'factory_erp.fabric_points_max',
            'type' => 'integer',
            // A roll with more points than this per 100 area units fails (buyers commonly ask 40, some 28 or 20).
            'schema' => ['minimum' => 1, 'maximum' => 1000],
            'default' => 40,
            'label' => 'factory_erp::rules.fabric_points_max.label',
            'description' => 'factory_erp::rules.fabric_points_max.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 143,
        ],
        [
            'key' => 'factory_erp.fabric_lot_fail',
            'type' => 'enum',
            // A 4-point lot fails on any failed roll, or only when all rolls together are over the limit.
            'schema' => ['enum' => ['any_roll', 'average']],
            'default' => 'any_roll',
            'label' => 'factory_erp::rules.fabric_lot_fail.label',
            'description' => 'factory_erp::rules.fabric_lot_fail.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 144,
        ],
        [
            'key' => 'factory_erp.fabric_sample_percent',
            'type' => 'integer',
            // Share of a lot's rolls a 4-point inspection should look at (the screen says how many; fewer is allowed and shown).
            'schema' => ['minimum' => 1, 'maximum' => 100],
            'default' => 10,
            'label' => 'factory_erp::rules.fabric_sample_percent.label',
            'description' => 'factory_erp::rules.fabric_sample_percent.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 145,
        ],
        [
            'key' => 'factory_erp.incoming_aql',
            'type' => 'enum',
            // The AQL of incoming checks by sample (trims, accessories), a column of database/data/aql.php.
            'schema' => ['enum' => ['2.5', '4.0']],
            'default' => '2.5',
            'label' => 'factory_erp::rules.incoming_aql.label',
            'description' => 'factory_erp::rules.incoming_aql.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 146,
        ],
        [
            'key' => 'factory_erp.failed_roll_in_lay',
            'type' => 'enum',
            // A roll that failed incoming inspection (or is of a rejected lot) laid in the cutting room: warn, or refuse the lay.
            'schema' => ['enum' => ['warn', 'block']],
            'default' => 'warn',
            'label' => 'factory_erp::rules.failed_roll_in_lay.label',
            'description' => 'factory_erp::rules.failed_roll_in_lay.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 147,
        ],
        [
            'key' => 'factory_erp.capa_prefix',
            'type' => 'string',
            // Start of a corrective action's number, then the year and a running number (CAPA gives CAPA-2026-00001).
            'schema' => ['pattern' => '^[A-Z0-9]{1,8}$'],
            'default' => 'CAPA',
            'label' => 'factory_erp::rules.capa_prefix.label',
            'description' => 'factory_erp::rules.capa_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'quality',
            'sort_order' => 150,
        ],
        [
            'key' => 'factory_erp.capa_due_days',
            'type' => 'integer',
            // A new corrective action is due this many days after it is opened.
            'schema' => ['minimum' => 1, 'maximum' => 365],
            'default' => 7,
            'label' => 'factory_erp::rules.capa_due_days.label',
            'description' => 'factory_erp::rules.capa_due_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 150,
        ],
        [
            'key' => 'factory_erp.capa_on_fail',
            'type' => 'enum',
            // After a failed incoming lot, final inspection or two inline reds in a row: nothing, offer one, or open one at once.
            'schema' => ['enum' => ['off', 'suggest', 'auto']],
            'default' => 'suggest',
            'label' => 'factory_erp::rules.capa_on_fail.label',
            'description' => 'factory_erp::rules.capa_on_fail.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 150,
        ],
        [
            'key' => 'factory_erp.dhu_warn_bp',
            'type' => 'integer',
            // A line's end-line DHU today at or above this rings the bell (500 = 5 defects per hundred pieces).
            'schema' => ['minimum' => 1, 'maximum' => 100000],
            'default' => 500,
            'label' => 'factory_erp::rules.dhu_warn_bp.label',
            'description' => 'factory_erp::rules.dhu_warn_bp.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'quality',
            'sort_order' => 150,
        ],
        [
            'key' => 'factory_erp.piece_rate_per',
            'type' => 'enum',
            // Operations' piece rates are written per piece, or per dozen (pay = pieces × rate ÷ 12, half up).
            'schema' => ['enum' => ['piece', 'dozen']],
            'default' => 'piece',
            'label' => 'factory_erp::rules.piece_rate_per.label',
            'description' => 'factory_erp::rules.piece_rate_per.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'pay',
            'sort_order' => 160,
        ],
        [
            'key' => 'factory_erp.piece_ticket_self',
            'type' => 'boolean',
            // Whether someone may write their own piece ticket (pay); off: another person writes it.
            'default' => false,
            'label' => 'factory_erp::rules.piece_ticket_self.label',
            'description' => 'factory_erp::rules.piece_ticket_self.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'pay',
            'sort_order' => 170,
        ],
        [
            'key' => 'factory_erp.shipment_number_prefix',
            'type' => 'string',
            'schema' => ['pattern' => '^[A-Z0-9]{1,8}$'],
            'default' => 'SH',
            'label' => 'factory_erp::rules.shipment_number_prefix.label',
            'description' => 'factory_erp::rules.shipment_number_prefix.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'orders',
            'sort_order' => 45,
        ],
        [
            'key' => 'factory_erp.paper_language',
            'type' => 'string',
            // Packing lists and commercial invoices go to buyers abroad: printed in this language whatever the screen's.
            'schema' => ['pattern' => '^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$'],
            'default' => 'en',
            'label' => 'factory_erp::rules.paper_language.label',
            'description' => 'factory_erp::rules.paper_language.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'orders',
            'sort_order' => 46,
        ],
        [
            'key' => 'factory_erp.lc_strict',
            'type' => 'boolean',
            // On: a shipment that breaks its L/C's terms is refused. Off: shipped once the person accepts the discrepancies.
            'default' => false,
            'label' => 'factory_erp::rules.lc_strict.label',
            'description' => 'factory_erp::rules.lc_strict.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'category' => 'export',
            'sort_order' => 180,
        ],
        [
            'key' => 'factory_erp.lc_expiry_warn_days',
            'type' => 'integer',
            'schema' => ['minimum' => 1, 'maximum' => 120],
            'default' => 15,
            'label' => 'factory_erp::rules.lc_expiry_warn_days.label',
            'description' => 'factory_erp::rules.lc_expiry_warn_days.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company', 'branch'],
            'category' => 'export',
            'sort_order' => 190,
        ],
        [
            'key' => 'factory_erp.export_permit_required',
            'type' => 'boolean',
            // Whether the country needs an export permit on each shipment (EXP in Bangladesh).
            'default' => false,
            'label' => 'factory_erp::rules.export_permit_required.label',
            'description' => 'factory_erp::rules.export_permit_required.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'country_specific' => true,
            'category' => 'export',
            'sort_order' => 200,
        ],
        [
            'key' => 'factory_erp.export_permit_label',
            'type' => 'string',
            // What the country calls it ("EXP" in Bangladesh).
            'schema' => ['minLength' => 1, 'maxLength' => 40],
            'default' => 'Export permit',
            'label' => 'factory_erp::rules.export_permit_label.label',
            'description' => 'factory_erp::rules.export_permit_label.description',
            'overridable_levels' => ['platform', 'partner', 'group', 'company'],
            'country_specific' => true,
            'category' => 'export',
            'sort_order' => 210,
        ],
    ],
    'menu' => [
        [
            'key' => 'factory_erp',
            'label' => 'factory_erp::module.menu',
            'route' => '/factory',
            'icon' => 'factory',
            'order' => 70,
            'children' => [
                ['key' => 'orders', 'label' => 'factory_erp::module.menu_orders', 'route' => '/factory', 'permission' => 'factory_erp.view'],
                ['key' => 'styles', 'label' => 'factory_erp::module.menu_styles', 'route' => '/factory/styles', 'permission' => 'factory_erp.view'],
                ['key' => 'bundles', 'label' => 'factory_erp::module.menu_bundles', 'route' => '/factory/bundles', 'permission' => 'factory_erp.view'],
                ['key' => 'output', 'label' => 'factory_erp::module.menu_output', 'route' => '/factory/output', 'permission' => 'factory_erp.view'],
                ['key' => 'wip', 'label' => 'factory_erp::module.menu_wip', 'route' => '/factory/wip', 'permission' => 'factory_erp.view'],
                ['key' => 'downtime', 'label' => 'factory_erp::module.menu_downtime', 'route' => '/factory/downtime', 'permission' => 'factory_erp.view'],
                ['key' => 'job_orders', 'label' => 'factory_erp::module.menu_job_orders', 'route' => '/factory/job-orders', 'permission' => 'factory_erp.subcontract'],
                ['key' => 'qc', 'label' => 'factory_erp::module.menu_qc', 'route' => '/factory/qc', 'permission' => 'factory_erp.view'],
                ['key' => 'inline', 'label' => 'factory_erp::module.menu_inline', 'route' => '/factory/inline', 'permission' => 'factory_erp.view'],
                ['key' => 'capas', 'label' => 'factory_erp::module.menu_capas', 'route' => '/factory/capas', 'permission' => 'factory_erp.view'],
                ['key' => 'qc_reports', 'label' => 'factory_erp::module.menu_qc_reports', 'route' => '/factory/qc-reports', 'permission' => 'factory_erp.view'],
                ['key' => 'incoming', 'label' => 'factory_erp::module.menu_incoming', 'route' => '/factory/incoming', 'permission' => 'factory_erp.view'],
                ['key' => 'lcs', 'label' => 'factory_erp::module.menu_lcs', 'route' => '/factory/lcs', 'permission' => 'factory_erp.view'],
                ['key' => 'tickets', 'label' => 'factory_erp::module.menu_tickets', 'route' => '/factory/tickets', 'permission' => 'factory_erp.produce'],
            ],
        ],
    ],
    'quick_actions' => [
        ['key' => 'order', 'label' => 'factory_erp::module.new_order', 'route' => '/factory?new=1', 'permission' => 'factory_erp.merchandise', 'icon' => 'factory'],
    ],
    'events' => ['factory_erp.lay.cut', 'factory_erp.bundles.created', 'factory_erp.stage.moved', 'factory_erp.bundle.moved', 'factory_erp.downtime.recorded',
        'factory_erp.job.sent', 'factory_erp.job.received', 'factory_erp.job.billed', 'factory_erp.incoming.inspected', 'factory_erp.incoming.decided',
        'factory_erp.inline.checked', 'factory_erp.capa.opened', 'factory_erp.capa.closed'],
    // Materials on the floor until finished goods come in (Accounting maps it to an account).
    'ledger_accounts' => [
        'factory_erp.wip' => ['label' => 'factory_erp::factory.posting_keys.wip', 'type' => 'asset'],
        // Goods shipped to buyers: the lines of the draft invoice a shipment makes.
        'factory_erp.export_sales' => ['label' => 'factory_erp::factory.posting_keys.export_sales', 'type' => 'income'],
        // Job work a vendor did: the vendor's bill puts it on this account (work in progress by default).
        'factory_erp.job_work' => ['label' => 'factory_erp::factory.posting_keys.job_work', 'type' => 'asset', 'cleared_by' => 'bills'],
    ],
    'attention' => [FactoryWidgets::class, TodayOutput::class, QualityToday::class, CapaOverdue::class, LcWidgets::class],
    // Sewing output, stage entries, bundle scans and line stops written on a phone without a network (not money).
    'sync_records' => [OutputSync::class, StageMoveSync::class, BundleMoveSync::class, DowntimeSync::class, IncomingSync::class, InlineCheckSync::class],
    'is_core' => false,
    'requires_consent' => false,
    'dashboard' => ['widgets' => [
        ['key' => 'open', 'label' => 'factory_erp::dashboard.open', 'type' => 'stat', 'provider' => FactoryWidgets::class, 'permission' => 'factory_erp.view', 'overview' => true],
        ['key' => 'shipping', 'label' => 'factory_erp::dashboard.shipping', 'type' => 'list', 'size' => 2, 'provider' => ShippingSoon::class, 'permission' => 'factory_erp.view'],
        ['key' => 'today', 'label' => 'factory_erp::dashboard.today', 'type' => 'stat', 'provider' => TodayOutput::class, 'permission' => 'factory_erp.view', 'overview' => true],
        ['key' => 'lines', 'label' => 'factory_erp::dashboard.lines', 'type' => 'bars', 'size' => 2, 'provider' => LineOutput::class, 'permission' => 'factory_erp.view'],
        ['key' => 'wip', 'label' => 'factory_erp::dashboard.wip', 'type' => 'stat', 'provider' => WorkInProgress::class, 'permission' => 'factory_erp.view'],
        ['key' => 'efficiency', 'label' => 'factory_erp::dashboard.efficiency', 'type' => 'bars', 'size' => 2, 'provider' => LineEfficiency::class, 'permission' => 'factory_erp.view'],
        ['key' => 'quality', 'label' => 'factory_erp::dashboard.quality', 'type' => 'stat', 'provider' => QualityToday::class, 'permission' => 'factory_erp.view'],
    ]],
    'settings' => ['pages' => [
        ['key' => 'setup', 'label' => 'factory_erp::module.menu_setup', 'route' => '/factory/setup', 'permission' => 'factory_erp.manage'],
        ['key' => 'defects', 'label' => 'factory_erp::module.menu_defects', 'route' => '/factory/defects', 'permission' => 'factory_erp.manage'],
        ['key' => 'downtime_reasons', 'label' => 'factory_erp::module.menu_downtime_reasons', 'route' => '/factory/downtime-reasons', 'permission' => 'factory_erp.manage'],
        ['key' => 'lines', 'label' => 'factory_erp::module.menu_lines', 'route' => '/factory/lines', 'permission' => 'factory_erp.manage'],
        ['key' => 'fields', 'label' => 'factory_erp::module.menu_fields', 'route' => '/factory/fields', 'permission' => 'factory_erp.manage'],
    ]],
];
