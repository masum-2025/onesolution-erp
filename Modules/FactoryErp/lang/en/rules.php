<?php

// Rule labels, key = part after "factory_erp.".
return [
    'consumption_basis' => [
        'label' => 'Consumption written per',
        'description' => 'A style\'s bill of materials says how much is used per dozen (garments) or per piece. Kept for a style when it is made.',
    ],
    'default_wastage_bp' => [
        'label' => 'Wastage a new material starts with',
        'description' => 'In hundredths of a per cent: 500 = 5%. Each line of a bill of materials can have its own.',
    ],
    'order_currency' => [
        'label' => 'Currency of new orders',
        'description' => 'Export orders are usually priced in the buyer\'s currency (three letters, e.g. USD).',
    ],
    'order_number_prefix' => [
        'label' => 'Order number prefix',
        'description' => 'Orders are numbered PREFIX-YEAR-00001.',
    ],
    'ship_warning_days' => [
        'label' => 'Days ahead to watch ship dates',
        'description' => 'Orders shipping within this many days show on the home; confirmed ones not in production yet ring the bell.',
    ],
    'over_issue' => [
        'label' => 'More material than an order needs',
        'description' => 'Warn: the store keeper is asked again and may say yes. Block: never more than the bill of materials works out.',
    ],
    'over_cut_bp' => [
        'label' => 'Extra pieces that may be cut',
        'description' => 'Above the order, per size and colour, in hundredths of a per cent: 300 = 3%.',
    ],
    'bundle_size' => [
        'label' => 'Pieces in a bundle',
        'description' => 'Most pieces tied in one bundle when a lay is cut. The cutting master can ask for another size on a lay.',
    ],
    'bundle_code_prefix' => [
        'label' => 'Bundle code start',
        'description' => 'Letters before the order number and bundle number on a bundle ticket (B- gives B-FO-2026-0001-0007).',
    ],
    'bundle_stage_order' => [
        'label' => 'Bundle stage order',
        'description' => 'Strict: a bundle goes through the stages one by one. Free: it may skip a stage (an order that is not washed).',
    ],
    'wip_idle_warn_days' => [
        'label' => 'Idle bundle warning (days)',
        'description' => 'A bundle lying at a stage longer than this is shown as idle on the work-in-progress board.',
    ],
    'job_order_prefix' => [
        'label' => 'Job order number start',
        'description' => 'Letters before the year and running number of a job order (JO gives JO-2026-00001).',
    ],
    'job_overdue_warn_days' => [
        'label' => 'Job order due warning (days)',
        'description' => 'An open job order due within this many days, or past due, is flagged.',
    ],
    'job_reject_deduct' => [
        'label' => 'Do not pay for vendor rejects',
        'description' => 'On: pieces the vendor spoiled are left out of its bill. Off: they are paid like good pieces.',
    ],
    'lay_end_allowance_bp' => [
        'label' => 'Material lost at ply ends',
        'description' => 'Added to the marker length for each ply, in hundredths of a per cent: 100 = 1%.',
    ],
    'marker_efficiency_warn_bp' => [
        'label' => 'Warn below marker efficiency',
        'description' => 'A marker that uses less of the material than this is marked as wasteful: 8000 = 80%.',
    ],
    'fabric_variance_warn_bp' => [
        'label' => 'Warn when lays use more material',
        'description' => 'Material used above what the marker lays should use, in hundredths of a per cent: 300 = 3%.',
    ],
    'output_by' => [
        'label' => 'Lines write output',
        'description' => 'Hour: every hour (the hour is chosen). Day: once a day.',
    ],
    'reject_warn_bp' => [
        'label' => 'Rejects that ring the bell',
        'description' => 'A line\'s rejects today at or above this share of what it made, in hundredths of a per cent: 500 = 5%.',
    ],
    'shift_minutes' => [
        'label' => 'Minutes a line works in a day',
        'description' => 'Used when the supervisor does not write the day\'s minutes. 480 = 8 hours.',
    ],
    'target_efficiency_bp' => [
        'label' => 'Target efficiency',
        'description' => 'An hour\'s target is set at this efficiency, in hundredths of a per cent: 6000 = 60%.',
    ],
    'efficiency_counts_helpers' => [
        'label' => 'Count helpers in efficiency',
        'description' => 'On: helpers\' minutes are available minutes too. Off: operators only.',
    ],
    'final_aql' => [
        'label' => 'AQL of final inspections',
        'description' => 'The sample size and the most defects a passing sample may have come from this column of the AQL table (general level II).',
    ],
    'ship_needs_final_pass' => [
        'label' => 'Ship only after a passed final inspection',
        'description' => 'On: an order cannot be marked shipped until its last final inspection passed.',
    ],
    'incoming_prefix' => [
        'label' => 'Incoming inspection number start',
        'description' => 'Letters before the year and running number of an incoming inspection (IQC gives IQC-2026-00001).',
    ],
    'fabric_points_basis' => [
        'label' => '4-point: points per 100 of',
        'description' => 'Square yards (width in inches, length in yards) or square metres (width in cm, length in metres). Rolls are measured in these units.',
    ],
    'fabric_points_max' => [
        'label' => '4-point: most points per 100',
        'description' => 'A roll with more points than this per 100 square yards (or metres) fails. Buyers commonly ask 40.',
    ],
    'fabric_lot_fail' => [
        'label' => '4-point: when a lot fails',
        'description' => 'Any roll: one failed roll fails the lot. Average: the lot fails only when all rolls together are over the limit.',
    ],
    'fabric_sample_percent' => [
        'label' => '4-point: share of rolls to check (%)',
        'description' => 'How many of a lot\'s rolls the inspector should look at. Fewer can be saved; the screen shows it.',
    ],
    'incoming_aql' => [
        'label' => 'AQL of incoming sample checks',
        'description' => 'For trims and accessories checked by sample: the sample size and the most defects allowed come from this column of the AQL table.',
    ],
    'failed_roll_in_lay' => [
        'label' => 'Failed rolls in the cutting room',
        'description' => 'Warn: the cutter sees a warning. Block: a lay with a roll that failed incoming inspection (or is of a rejected lot) is refused.',
    ],
    'final_aql_minor' => [
        'label' => 'AQL for minor defects (final)',
        'description' => 'A final inspection passes when it has no critical defect, majors within the final AQL and minors within this AQL. Each kind of defect says whether it is critical, major or minor.',
    ],
    'inline_sample_size' => [
        'label' => 'Inline check: pieces per operator',
        'description' => 'How many pieces the QC checks from each operator in one round (7 is common). The checker can change it for one check.',
    ],
    'inline_yellow_at' => [
        'label' => 'Inline check: yellow from',
        'description' => 'A round with this many defects or more shows yellow (watch the operator).',
    ],
    'inline_red_at' => [
        'label' => 'Inline check: red from',
        'description' => 'A round with this many defects or more shows red (stop and fix). Two reds in a row on one operator suggest a corrective action.',
    ],
    'capa_prefix' => [
        'label' => 'Corrective action number start',
        'description' => 'The start of a corrective action\'s number, then the year and a running number (CAPA gives CAPA-2026-00001).',
    ],
    'capa_due_days' => [
        'label' => 'Days to finish a corrective action',
        'description' => 'A new corrective action is due this many days after it is opened (the owner can be given another day).',
    ],
    'capa_on_fail' => [
        'label' => 'Corrective action after a failure',
        'description' => 'After a failed incoming lot, a failed final inspection or two reds in a row: Off — nothing; Suggest — the screen offers to open one, filled in; Auto — one is opened at once, owned by the checker.',
    ],
    'dhu_warn_bp' => [
        'label' => 'DHU that rings the bell',
        'description' => 'A line\'s end-line DHU today at or above this, in hundredths: 500 = 5 defects per hundred pieces.',
    ],
    'piece_rate_per' => [
        'label' => 'Piece rates are written per',
        'description' => 'Piece: pay = pieces × rate. Dozen: pay = pieces × rate ÷ 12, half up.',
    ],
    'piece_ticket_self' => [
        'label' => 'People may write their own piece tickets',
        'description' => 'Off: a supervisor writes an operator\'s tickets (pay is checked by someone else).',
    ],
    'shipment_number_prefix' => [
        'label' => 'Shipment number prefix',
        'description' => 'Shipments are numbered PREFIX-YEAR-00001.',
    ],
    'paper_language' => [
        'label' => 'Language of shipping papers',
        'description' => 'Packing lists and commercial invoices print in this language (a code such as en), whatever the screen\'s. The person printing can still choose another.',
    ],
    'lc_strict' => [
        'label' => 'Refuse shipments that break the L/C',
        'description' => 'On: a shipment that breaks its letter of credit\'s terms (late, over the amount, part shipment not allowed, expired) is refused. Off: it ships once the person accepts the discrepancies.',
    ],
    'lc_expiry_warn_days' => [
        'label' => 'Days ahead to warn of an L/C\'s expiry',
        'description' => 'Open letters of credit expiring within this many days ring the bell.',
    ],
    'export_permit_required' => [
        'label' => 'Shipments need an export permit',
        'description' => 'On: an export (a shipment in a foreign currency) is not shipped without its export permit number (EXP in Bangladesh). A sale at home in the company\'s own currency needs none.',
    ],
    'export_permit_label' => [
        'label' => 'Name of the export permit',
        'description' => 'What the country calls it, shown on the shipment and its papers (EXP in Bangladesh).',
    ],
    'packing_prefix' => [
        'label' => 'Packing list number start',
        'description' => 'Letters before the year and running number of a packing list (PL gives PL-2026-00001).',
    ],
    'pack_part_carton' => [
        'label' => 'Part cartons',
        'description' => 'Solid packing: Allow — pieces that do not fill a carton go in one part carton; Leave — they stay for another packing list.',
    ],
    'pack_over_percent' => [
        'label' => 'Pack more than ordered (%)',
        'description' => 'How much more than the order quantity of each variant may be packed, in percent. 0 means never more than ordered.',
    ],
    'pack_needs_own_permission' => [
        'label' => 'Packing needs its own permission',
        'description' => 'On: only people with the packing permission make and pack lists. Off: people who write production can do it too (small factories).',
    ],
    'carton_label_size' => [
        'label' => 'Carton label size',
        'description' => 'One 100 × 150 mm label per page (label printers) or four labels on an A4 sheet.',
    ],
    'ship_from_packing_list' => [
        'label' => 'Ship from packing lists',
        'description' => 'Optional: a shipment takes cartons from packing lists or has them typed in. Required: a shipment leaves only with packing lists.',
    ],
    'commercial_needs_own_permission' => [
        'label' => 'Commercial work needs its own permission',
        'description' => 'On: only people with the commercial permission open BTB L/Cs, ask for amendments and keep permits. Off: merchandisers may do it too (small companies).',
    ],
    'btb_limit_percent' => [
        'label' => 'BTB limit (% of the buyer\'s L/C)',
        'description' => 'Back-to-back L/Cs against one buyer\'s L/C may come to at most this share of its amount.',
    ],
    'btb_over_limit' => [
        'label' => 'Going over the BTB limit',
        'description' => 'Warn: allowed after the person ticks that they accept it. Block: refused.',
    ],
    'btb_maturity_warn_days' => [
        'label' => 'Days ahead to warn of BTB payments',
        'description' => 'Accepted BTB L/Cs maturing within this many days (or already due) ring the bell.',
    ],
    'lc_amend_needs_approval' => [
        'label' => 'L/C amendments need approval',
        'description' => 'On: once an L/C is in use, its amount, dates and terms change only by an amendment another person approves. Off: applied at once.',
    ],
    'export_permit_types' => [
        'label' => 'Permits kept per L/C',
        'description' => 'Papers the country wants for an export L/C (Bangladesh: UD and UP).',
    ],
    'permit_file_max_kb' => [
        'label' => 'Largest scan (KB)',
        'description' => 'PDF, JPG or PNG scans of permits and export documents up to this size.',
    ],
    'export_doc_prefix' => [
        'label' => 'Export document set prefix',
        'description' => 'Start of a document set number, then the year and a running number (ED gives ED-2026-00001).',
    ],
    'export_docs_complete_to_submit' => [
        'label' => 'All documents done before the bank',
        'description' => 'On: a set goes to the bank only when every document the L/C asks for is ticked done.',
    ],
    'presentation_days' => [
        'label' => 'Days to present documents',
        'description' => 'Days after the last shipment the documents may reach the bank (21 under UCP 600 unless the L/C says otherwise). Later is shown as a discrepancy.',
    ],
    'export_due_warn_days' => [
        'label' => 'Days ahead to warn of export payments',
        'description' => 'Accepted document sets due within this many days (or past due) ring the bell.',
    ],
    'erq_percent' => [
        'label' => 'Retention quota (ERQ) %',
        'description' => 'Share of each export realisation kept in the foreign currency account. Set by the country or bank; 0 keeps none.',
    ],
    'cash_incentive_percent' => [
        'label' => 'Cash incentive %',
        'description' => 'Government cash incentive on realised export value. 0 = the company does not claim one.',
    ],
    'incentive_prefix' => [
        'label' => 'Incentive claim number prefix',
        'description' => 'Start of a cash incentive claim number, then the year and a running number (CI gives CI-2026-00001).',
    ],
    'categories' => [
        'materials' => 'Materials',
        'orders' => 'Orders',
        'floor' => 'Floor',
        'efficiency' => 'Efficiency',
        'quality' => 'Quality',
        'pay' => 'Pay',
        'export' => 'Export',
        'packing' => 'Packing',
    ],
];
