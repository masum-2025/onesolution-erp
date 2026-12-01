<?php

// The module Studio (VB-3): the platform's own tool for module blueprints.
return [
    'messages' => [
        'created' => 'Blueprint started.',
        'saved' => 'Blueprint saved.',
        'deleted' => 'Blueprint removed.',
        'generated' => 'The module\'s code was made. Run the next steps shown below.',
        'updated_code' => 'The module\'s generated code was brought up to date. Run the next steps shown below.',
        'ai_drafted' => 'The AI made a draft. Check every part before you make code.',
        'publication_sent' => 'Sent for approval. Another owner of the platform approves it before companies can install it.',
        'publication_approved' => 'Approved. Companies can now install this version.',
        'publication_rejected' => 'Rejected. The draft is unchanged; fix it and send it again.',
        'publication_retired' => 'Retired. No new installs; companies that have it keep using it.',
        'package_imported' => '{1} 1 blueprint imported as a draft.|[2,*] :count blueprints imported as drafts.',
    ],
    'errors' => [
        'not_house' => 'The Studio is for the platform\'s own team only.',
        'not_found' => 'This blueprint was not found. It may have been removed.',
        'key_taken' => 'Another blueprint already uses this key. Choose a different key.',
        'changed_meanwhile' => 'Someone saved this blueprint while you were editing. Reload it, then make your change again.',
        'unknown_module' => 'There is no module made from a blueprint with this key. Choose one from the list.',
        'unknown_template' => 'This template is not available. Choose one from the list.',
        'generate_off' => 'Code is made on a developer\'s computer only. Download the blueprint and run make:erp-module there.',
        'ai_unavailable' => 'The AI cannot be reached right now. Start from an empty blueprint, or try again in a few minutes.',
        'ai_bad_draft' => 'The AI could not make a usable blueprint from this description. Describe the module more simply (what is recorded, who uses it), then try again.',
        'has_problems' => 'Nothing was written. Fix the problems listed, then try again.',
        'already_pending' => 'A version of this app already waits for approval. Wait for the decision, or reject it first.',
        'own_publication' => 'You sent this version, so another owner must approve it.',
        'publication_not_found' => 'This published version was not found.',
        'publication_decided' => 'Someone decided this version meanwhile. Reload the list.',
        'not_package' => 'This file is not a Studio package. Choose a .ospkg.json file exported from the Studio.',
        'package_version' => 'This package was made by a newer version of the platform. Update this installation, then import it again.',
        'bad_package' => 'This package is damaged or edited by hand: it must have 1 to :max blueprints, each with its own key once. Export it again from the Studio.',
        'package_item_missing' => 'The blueprint ":key" is not in this package. Choose the file again.',
        'package_refused' => 'Nothing was imported. Some chosen blueprints are damaged or have problems; leave them out or fix them first.',
    ],
    'validation' => [
        'too_big' => 'The blueprint is too large (at most :kb KB). Split it into smaller modules.',
        'too_deep' => 'The blueprint nests too deeply. Check that it is a module blueprint.',
    ],
];
