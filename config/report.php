<?php

// Defaults of the summary sent by email. Set up in the panel: Settings, Reporting.
return [
    'enabled' => false,
    'recipients' => [],

    // daily, weekly or monthly
    'frequency' => 'weekly',
    'weekday' => 1, // 0 is Sunday
    'monthday' => 1,
    'time' => '08:00',
    'timezone' => env('APP_TIMEZONE', 'UTC'),
];
