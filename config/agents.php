<?php

/*
 * What an agent can do in KUBO, and what stays with a person. kubo:agent-check
 * holds every route that changes something, and every Livewire screen, to this
 * map; a new one that is not on it fails the check.
 *
 * Each entry says one of:
 *   'command' => the kubo command that does the same, under the same rules
 *                (preview, digest, apply, receipt);
 *   'person'  => why only a person does it: their own judgement or sign-in,
 *                or the personal data of pupils, which no agent sees;
 *   'machine' => an endpoint that a machine already calls;
 *   'todo'    => an agent needs it and there is no command yet.
 *
 * Keys are "METHOD path" as `php artisan route:list` shows them ("ANY" for a
 * route that takes every method); a key ending in * covers every path below it.
 *
 * The todo list is a ratchet, like the baselines in config/design.php: it may
 * get shorter, never longer. When a command takes a todo off the list, lower
 * todo_baseline in the same change.
 */

return [
    'todo_baseline' => 19,

    // Not actions on a school: the framework's own endpoints and pass-throughs.
    'skip' => [
        'ANY /',
        'ANY kolibri-proxy/*',
        'POST _ignition/*',
        'POST livewire/*',
    ],

    'routes' => [
        // ---- Done by command ----
        'POST install/*' => ['command' => 'kubo:install'],
        'POST settings/logo' => ['command' => 'kubo:school-logo'],
        'POST settings/photo' => ['command' => 'kubo:school-photo'],
        'DELETE settings/photo' => ['command' => 'kubo:school-photo'],
        'POST settings/report-type' => ['command' => 'kubo:setting'],
        'POST settings/term-card-layout' => ['command' => 'kubo:setting'],
        'POST settings/period-mode' => ['command' => 'kubo:setting'],
        'POST settings/term-mark' => ['command' => 'kubo:setting'],
        'POST settings/gate-by-lesson-plan' => ['command' => 'kubo:setting'],
        'POST backups/contact' => ['command' => 'kubo:setting'],
        'POST settings/grade' => ['command' => 'kubo:structure'],
        'DELETE settings/grade/{grade}' => ['command' => 'kubo:structure'],
        'POST settings/grade/{grade}/color' => ['command' => 'kubo:structure'],
        'POST settings/grade/{grade}/login' => ['command' => 'kubo:structure'],
        'POST settings/subject' => ['command' => 'kubo:structure'],
        'DELETE settings/subject/{subject}' => ['command' => 'kubo:structure'],
        'POST settings/subject/{subject}/counts-total' => ['command' => 'kubo:structure'],
        'POST settings/offering' => ['command' => 'kubo:structure'],
        'DELETE settings/offering/{offering}' => ['command' => 'kubo:structure'],
        'POST settings/offering/{offering}/rename' => ['command' => 'kubo:structure'],
        'POST api/offerings' => ['command' => 'kubo:structure'],
        'DELETE api/offerings/{offering}' => ['command' => 'kubo:structure'],
        'POST settings/class-subject' => ['command' => 'kubo:structure'],
        'POST settings/class-subject/remove' => ['command' => 'kubo:structure'],
        'POST settings/class-subject/counting' => ['command' => 'kubo:structure'],
        'POST settings/teacher' => ['command' => 'kubo:structure'],
        'POST settings/teacher/remove' => ['command' => 'kubo:structure'],
        'POST settings/teacher/principal' => ['command' => 'kubo:structure'],
        'POST settings/teacher/subjects' => ['command' => 'kubo:structure'],
        'POST settings/term/{term}/lock' => ['command' => 'kubo:structure'],
        'POST settings/period' => ['command' => 'kubo:structure'],
        'DELETE settings/period/{period}' => ['command' => 'kubo:structure'],
        'POST settings/modules/{slug}' => ['command' => 'kubo:structure'],
        // Staff accounts, never a password or PIN; the subject teaching that the
        // edit page also sets is in kubo:structure.
        'POST users' => ['command' => 'kubo:staff'],
        'PUT users/{user}' => ['command' => 'kubo:staff'],
        'DELETE users/{user}' => ['command' => 'kubo:staff'],
        'POST users/{user}/toggle-archive' => ['command' => 'kubo:staff'],
        'POST users/{user}/toggle-health-access' => ['command' => 'kubo:staff'],

        // ---- A machine already calls it ----
        'POST api/backup/report' => ['machine' => 'the backup job reports each backup here'],

        // ---- Stays with a person ----
        'POST login' => ['person' => 'signing in is the person themselves'],
        'POST password/change' => ['person' => 'a password is chosen by its owner'],
        'POST users/{user}/pin' => ['person' => 'a PIN is chosen by its owner, at school with the headmaster'],
        'POST users/{user}/reset-password' => ['person' => 'a password is chosen by its owner'],
        'POST assessment' => ['person' => "a teacher's marks: their judgement, about named pupils"],
        'DELETE assessment/{assessment}' => ['person' => "a teacher's marks: their judgement, about named pupils"],
        'POST assessment/*' => ['person' => "a teacher's marks: their judgement, about named pupils"],
        'POST scorebook/*' => ['person' => "a teacher's marks and attendance, about named pupils"],
        'POST health/*' => ['person' => 'the health records of minors'],
        'PUT health/*' => ['person' => 'the health records of minors'],
        'DELETE health/*' => ['person' => 'the health records of minors'],
        'POST lesson-plans' => ['person' => "a teacher's own lesson plans"],
        'PUT lesson-plans/{lessonPlan}' => ['person' => "a teacher's own lesson plans"],
        'DELETE lesson-plans/{lessonPlan}' => ['person' => "a teacher's own lesson plans"],
        'POST lesson-plans/{lessonPlan}/sign-off' => ['person' => "the headmaster's sign-off of a teacher's plan"],
        'POST exercises' => ['person' => "a teacher's own exercises"],
        'PUT exercises/{exercise}' => ['person' => "a teacher's own exercises"],
        'DELETE exercises/{exercise}' => ['person' => "a teacher's own exercises"],
        'POST content/clone' => ['person' => "a teacher's own exercises"],
        'POST learn/*' => ['person' => "a pupil's own exercise"],
        'POST demo/*' => ['person' => 'the public demo only'],

        // ---- Todo: an agent needs it, no command yet ----
        'POST settings/assessment-type/{assessmentType}' => ['todo' => 'assessment types (kubo:structure)'],
        'POST settings/grade-band' => ['todo' => 'grade bands (kubo:structure)'],
        'POST settings/grade-band/{band}' => ['todo' => 'grade bands (kubo:structure)'],
        'DELETE settings/grade-band/{band}' => ['todo' => 'grade bands (kubo:structure)'],
        'POST settings/staff-status' => ['todo' => 'staff statuses (kubo:structure)'],
        'DELETE settings/staff-status/{staffStatus}' => ['todo' => 'staff statuses (kubo:structure)'],
        'POST settings/role-permissions/{role}' => ['todo' => 'what each role may do'],
        'POST settings/instructional-hours' => ['todo' => 'instructional hours'],
        'POST timetable/{offering}' => ['todo' => 'the timetable'],
        'POST timetable/{offering}/hours' => ['todo' => 'instructional hours'],
        'POST rollover' => ['todo' => 'the year-end rollover'],
        'POST rollover/{schoolyear}/promote' => ['todo' => 'the year-end rollover'],
        'POST rollover/{schoolyear}/new-students' => ['todo' => 'the year-end rollover'],
        'POST kolibri/curricula/{slug}/install' => ['todo' => 'Kolibri curricula'],
        'POST kolibri/mapping' => ['todo' => 'mapping Kolibri content to skills'],
        'DELETE kolibri/mapping/{mapId}' => ['todo' => 'mapping Kolibri content to skills'],
        'POST api/offerings/toggle' => ['todo' => 'toggles offerings.activated, a column a migration dropped: remove the route'],
    ],

    // Livewire screens, by class in app/Livewire. A screen's actions do not show
    // as routes, so each screen is classified as a whole.
    'livewire' => [
        'Contact' => ['person' => "pupils' families and their contacts"],
        'PupilContacts' => ['person' => "pupils' families and their contacts"],
        'LivewireUser' => ['person' => "a pupil's own profile"],
        'HealthDesk' => ['person' => 'the health records of minors'],
        'PupilHealth' => ['person' => 'the health records of minors'],
        'PrepareReports' => ['person' => "a teacher's marks and remarks, about named pupils"],
        'ExerciseCreator' => ['person' => "a teacher's own exercises"],
        'StudentImport' => ['command' => 'kubo:import'],
        'CurriculumMapper' => ['todo' => 'mapping Kolibri content to skills'],
        'Termreports' => ['todo' => 'report books and term cards as files'],
        'Students' => ['reads' => 'lists pupils, changes nothing'],
        'Users' => ['reads' => 'lists staff, changes nothing'],
    ],
];
