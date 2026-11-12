<?php

return [
    'templates' => [
        'label' => 'Designs that can be chosen',
        'description' => 'A school chooses its website design (template) from these. One you turn off here is not offered to anyone below.',
        'options' => ['school' => 'School (colourful)', 'minimal' => 'Minimal', 'premium' => 'Premium (ink and gold)', 'campus' => 'Campus (college, university)', 'madrasa' => 'Madrasa (green and gold)'],
    ],
    'default_template' => [
        'label' => 'Design a new website starts with',
        'description' => 'Chosen first when a school starts its website. Any other offered design can still be picked.',
        'options' => ['school' => 'School (colourful)', 'minimal' => 'Minimal', 'premium' => 'Premium (ink and gold)', 'campus' => 'Campus (college, university)', 'madrasa' => 'Madrasa (green and gold)'],
    ],
    'starter_blocks' => [
        'label' => 'Parts of a new home page',
        'description' => 'A new website\'s home page is made with these parts, in this order. The school can change them later.',
    ],
    'max_pages' => [
        'label' => 'Pages at most',
        'description' => 'No more pages can be added to a website (set per plan).',
    ],
    'max_media_mb' => [
        'label' => 'Largest file (MB)',
        'description' => 'A bigger picture or PDF cannot be uploaded.',
    ],
    'own_domain' => [
        'label' => 'Website on its own domain',
        'description' => 'When on, a school may put its website on a domain it bought (such as www.yourschool.edu.bd).',
    ],
    'enquiry_retention_days' => [
        'label' => 'Keep admission enquiries (days)',
        'description' => 'After this many days, enquiries from the website, with their names and numbers, are removed by themselves.',
    ],
    'enquiry_per_phone_day' => [
        'label' => 'Enquiries per number a day',
        'description' => 'One mobile number cannot send more enquiries than this in a day (against spam).',
    ],
    'enquiry_notify_email' => [
        'label' => 'Mail on a new enquiry',
        'description' => 'When on, the people who handle enquiries get a mail when one comes (the class only, no names or numbers).',
    ],
    'categories' => [
        'website' => 'Website',
    ],
];
