<?php

// The module Studio (VB-3): the platform's own tool for module blueprints.
return [
    'messages' => [
        'created' => 'Blueprint started.',
        'saved' => 'Blueprint saved.',
        'deleted' => 'Blueprint removed.',
        'generated' => 'The module\'s code was made. Run the next steps shown below.',
        'updated_code' => 'The module\'s generated code was brought up to date. Run the next steps shown below.',
    ],
    'errors' => [
        'not_house' => 'The Studio is for the platform\'s own team only.',
        'not_found' => 'This blueprint was not found. It may have been removed.',
        'key_taken' => 'Another blueprint already uses this key. Choose a different key.',
        'changed_meanwhile' => 'Someone saved this blueprint while you were editing. Reload it, then make your change again.',
        'unknown_module' => 'There is no module made from a blueprint with this key. Choose one from the list.',
        'generate_off' => 'Code is made on a developer\'s computer only. Download the blueprint and run make:erp-module there.',
        'has_problems' => 'Nothing was written. Fix the problems listed, then try again.',
    ],
    'validation' => [
        'too_big' => 'The blueprint is too large (at most :kb KB). Split it into smaller modules.',
        'too_deep' => 'The blueprint nests too deeply. Check that it is a module blueprint.',
    ],
];
