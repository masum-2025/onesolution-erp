<?php

// Product development messages: errors (with what to do next) and validation.
return [
    'errors' => [
        'not_company_unit' => 'Choose a company, branch or department; a group does not develop products.',
        'no_currency' => 'The company has no currency yet. Set its country or currency first.',
        'style_not_found' => 'Style not found. Choose one of the company\'s styles.',
        'tech_pack_not_found' => 'Tech pack not found. Reload the style.',
        'file_not_found' => 'File not found. Reload the tech pack.',
        'sample_not_found' => 'Sample not found. Reload the list.',
        'sample_type_not_found' => 'Sample type not found. Reload the setup.',
        'cost_component_not_found' => 'Cost component not found. Reload the setup.',
        'cost_sheet_not_found' => 'Cost sheet not found. Reload the list.',
        'order_not_found' => 'Order not found here. Reload the list.',
        'unit_not_found' => 'Branch or department not found here. Choose another one.',
        'preset_not_found' => 'That ready-made list does not exist. Choose one from the list.',
        'wrong_status' => 'This cannot be done while it is ":status". Reload to see where it stands.',
        'own_record' => 'Someone else has to approve this; you cannot approve your own cost sheet.',
        'unknown_step' => 'Unknown action. Reload the page.',
        'version_conflict' => 'Someone changed this meanwhile. Reload and try again.',
        'open_tech_pack' => 'Version :version of this tech pack is still a draft. Change or release that one first.',
        'open_cost_sheet' => 'Cost sheet :number revision :revision is not approved yet. Change, submit or approve that one first.',
        'inactive' => '":code" is switched off. Switch it on in setup or choose another one.',
        'tech_pack_of_other_style' => 'That tech pack belongs to another style. Choose one of this style\'s versions.',
        'not_same_currency' => 'The currencies differ. Choose the same currency.',
        'no_approved_sheet' => 'This style has no approved cost sheet yet. Approve one to compare with the order.',
        'empty_sheet' => 'The cost sheet adds up to nothing. Add materials, minutes or costs first.',
    ],
    'validation' => [
        'member' => 'Choose a person who works in this company.',
        'not_future' => 'The date cannot be in the future.',
        'code_used' => 'This code is already used by another entry.',
        'component' => 'Choose a cost component of the same kind as the line.',
        'file_type' => 'This kind of file is not accepted. Use one of: :types.',
        'file_size' => 'The file is too big. The largest allowed is :max KB.',
    ],
];
