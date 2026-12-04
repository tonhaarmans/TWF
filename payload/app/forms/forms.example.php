<?php
declare(strict_types=1);

/*
 * BWP Forms 0.5b project configuration.
 *
 * Generate the export password hash once:
 * php -r "echo password_hash('YOUR-PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"
 */
return [
    'recipient' => 'registrations@example.com',
    'from' => 'website@example.com',

    'export' => [
        'password_hash' => '',
        'columns' => [
            'schema_version',
            'registration_id',
            'submitted_at',
            'form',
            'course_id',
            'course',
            'course_date',
            'delivery',
            'name',
            'email',
            'company',
            'phone',
            'participants',
            'message',
            'language',
            'privacy',
            'status',
        ],
    ],

    'forms' => [
        'course-registration' => [
            'subject' => 'Course registration',
            'fields' => [
                'course' => ['required'=>true, 'max'=>200],
                'course_id' => ['max'=>100],
                'course_date' => ['max'=>100],
                'delivery' => ['max'=>100],
                'language' => ['max'=>20],
                'name' => ['required'=>true, 'max'=>160],
                'email' => ['required'=>true, 'type'=>'email', 'max'=>254],
                'company' => ['max'=>200],
                'phone' => ['max'=>80],
                'participants' => ['max'=>10],
                'message' => ['max'=>5000],
                'privacy' => ['required'=>true, 'max'=>10],
            ],
            'confirmation' => [
                'enabled' => true,
                'subject' => 'Bevestiging inschrijving',
                'message' => "Beste {name},\n\nWe hebben je inschrijving voor {course} ontvangen.\n\nReferentie: {registration_id}\n\nMet vriendelijke groet",
            ],
        ],
    ],
];
