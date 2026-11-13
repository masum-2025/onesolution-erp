<?php

// Notice messages and errors.
return [
    'removed' => 'Draft removed.',
    'sending' => 'Sending now. The counts fill in when everyone has it.',
    'scheduled' => 'Saved to go later. You can cancel it until then.',
    'cancelled' => 'Notice cancelled. Nobody got it.',
    'template_removed' => 'Template removed. Notices written from it stay as they are.',
    'errors' => [
        'not_company_unit' => 'Notices belong to a company or one of its branches. Open one of them first.',
        'notice_not_found' => 'This notice was not found, or it is not yours to change.',
        'template_not_found' => 'This template was not found. Reload the list.',
        'version_conflict' => 'Someone changed this meanwhile. Reload it and make your change again.',
        'not_changeable' => 'This notice is already sent or cancelled and cannot change. Write a new one.',
        'audience_not_allowed' => 'You may send only to students and guardians of your own sections. Choose your sections, or ask the office to send it.',
        'no_recipients' => 'Nobody would get this notice. Choose staff, people, or a class or section that has students.',
        'role_not_here' => 'A chosen role is not used here. Choose the roles again.',
        'person_not_here' => 'A chosen person is not a member here. Choose the people again.',
        'education_off' => 'Classes and students can be chosen only where Education is turned on.',
        'session_not_here' => 'This session was not found or is closed. Choose an open session.',
        'section_not_here' => 'A chosen section is not in this session here. Choose the sections again.',
        'unknown_field' => ':field is not a field you can use. Use {name}, {organization}, {student_name}, {class}, {section}, {roll} or {due_amount}.',
        'personal_field_on_website' => 'A notice shown on the website cannot use fields about one person (like {student_name}). Remove them, or turn off "Show on website".',
        'no_acknowledgement' => 'This notice does not ask to be acknowledged.',
        'sms_off' => 'SMS is not turned on for your account. Ask your service provider to turn it on in Messaging settings, or send without SMS.',
        'sms_daily_limit' => 'This would pass today\'s SMS limit of :limit (:left left). Send tomorrow, send without SMS, or ask an admin to raise the limit.',
    ],
];
