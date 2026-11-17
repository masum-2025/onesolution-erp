<?php

// Lesson plan messages and errors.
return [
    'syllabus_deleted' => 'Syllabus deleted.',
    'validation' => [
        'file_size' => 'The file is too big. Keep it under :max MB.',
    ],
    'errors' => [
        'not_company_unit' => 'Open an institution or one of its campuses: a group has no classes of its own.',
        'session_not_found' => 'That session does not exist here. Open Education and start a session first.',
        'level_not_found' => 'That class does not exist here.',
        'syllabus_not_found' => 'That syllabus does not exist here.',
        'lesson_not_found' => 'That lesson does not exist in this syllabus.',
        'topic_not_found' => 'That topic does not exist in the syllabus this section follows.',
        'section_not_found' => 'That section does not exist at this campus, or it is not yours to see.',
        'student_not_found' => 'No student is linked to your login here, or they are not in a section yet. Ask the school.',
        'version_conflict' => 'Someone changed this a moment ago. It is fresh now; make your change again.',
        'not_your_subject' => 'You can plan only the subjects you teach in that section. Ask the head to add you as its subject teacher.',
        'not_in_curriculum' => 'This subject is not in the class curriculum for that session. Add it to the curriculum in Education first.',
        'syllabus_exists' => 'This class already has a syllabus for this subject and session. Open it instead.',
        'taught' => 'Some of this is already taught in a section, so it cannot be deleted. Change its title instead.',
        'future_day' => 'The day taught cannot be after today.',
        'bad_link' => 'Pick a published lecture or homework of this section and subject.',
        'not_shared' => 'The school does not show lesson plans to families.',
        'bad_file' => 'Keep a PDF or a picture (JPG, PNG or WebP) as the syllabus file.',
    ],
];
