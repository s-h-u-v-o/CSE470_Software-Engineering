<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Scheduled operating calendar (F11)
    |--------------------------------------------------------------------------
    |
    | Availability is reported only inside scheduled operating time. Weekdays
    | use ISO-8601 numbering: 1 = Monday, 7 = Sunday. Times use the application
    | timezone (config('app.timezone')).
    |
    */
    'default' => [
        'days' => [1, 2, 3, 4, 5, 6, 7],
        'start' => '08:00',
        'end' => '18:00',
    ],

    /*
    | Optional per-category overrides, keyed by AssetCategory name.
    |
    | Example:
    | 'Ultrasound' => [
    |     'days' => [1, 2, 3, 4, 5],
    |     'start' => '09:00',
    |     'end' => '17:00',
    | ],
    */
    'categories' => [],
];
