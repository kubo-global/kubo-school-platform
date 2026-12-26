<?php

// The rest comes from Laravel's own defaults. A file a day, the last 14 kept: a
// school's server has nobody who empties one log that keeps growing.
return [
    'default' => env('LOG_CHANNEL', 'daily'),

    'channels' => [
        // What LOG_CHANNEL=stack in an older .env means: by itself it is one file.
        'stack' => ['driver' => 'stack', 'channels' => explode(',', (string) env('LOG_STACK', 'daily'))],
    ],
];
