<?php

// Rule labels, key = part after "recognition.".
return [
    'approval_amount' => ['label' => 'Cash award above this needs a second person', 'description' => 'A cash award larger than this amount waits until someone else approves it. 0: every cash award needs approval. Awards without cash never wait.'],
    'web_needs_consent' => ['label' => 'Ask before showing on the website', 'description' => 'A name goes on the website\'s wall of fame only after the person (or a student\'s guardian) agreed, in the portal or as recorded by the office.'],
    'portal_shows_awards' => ['label' => 'People see their awards in the portal', 'description' => 'Students, guardians and employees see their own approved awards in the portal and can agree to show them on the website.'],
];
