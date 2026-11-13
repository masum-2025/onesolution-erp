<?php

// Class lecture messages and errors.
return [
    'deleted' => 'Draft deleted.',
    'errors' => [
        'not_company_unit' => 'Open an institution or one of its campuses: a group has no classes of its own.',
        'lecture_not_found' => 'That lecture does not exist here, or it is not yours to see.',
        'section_not_found' => 'That section does not exist here.',
        'file_not_found' => 'That file is not on this lecture.',
        'student_not_found' => 'No student is linked to your login here, or they are not in a section yet. Ask the school.',
        'version_conflict' => 'Someone changed this lecture a moment ago. It is fresh now; make your change again.',
        'wrong_status' => 'This cannot be done now: the lecture has moved on. Look at it again.',
        'not_your_subject' => 'You can post and change lectures only for the subjects you teach in that section. Ask the head teacher to name you as its teacher.',
        'subject_not_in_section' => 'That subject is not taught in this section (it is not in the class\'s curriculum).',
        'own_approval' => 'You posted this lecture, so someone else approves it.',
        'too_many_files' => 'You can add :max files here. Remove one first.',
        'homework_not_found' => 'That homework does not exist here, or it is not yours to see.',
        'submission_not_found' => 'There is no answer here yet. Send the answer first, then add files.',
        'live_class_not_found' => 'That live class does not exist here, or it is not yours to see.',
        'homework_closed' => 'This homework takes no more answers. Ask the teacher if you still need to send one.',
        'too_late' => 'The last day for this homework was :date, and the school takes no late answers. Talk to the teacher.',
        'already_checked' => 'The teacher has already checked this answer, so it cannot be changed. The teacher can send it back to do again.',
        'teacher_busy' => 'The teacher has another live class then: ":title" (:time). Pick another time.',
        'section_busy' => 'This section has another live class then: ":title" (:time). Pick another time.',
        'join_not_open' => 'You can join from :minutes minutes before the class starts until it ends.',
        'not_started' => 'Attendance is taken once the class has started.',
        'class_over' => 'This class is over, so it cannot be changed or cancelled.',
    ],
    'validation' => [
        'file_size' => 'This file is too big: a lecture file may be up to :max MB.',
        'file_type' => 'Add a PDF, a picture (JPG, PNG, WebP), a Word (.docx) or a PowerPoint (.pptx) file.',
        'video' => 'Give an https link to a video on :sites.',
    ],
];
