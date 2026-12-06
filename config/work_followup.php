<?php

return [
    // Room sources are explicitly enabled; deployment never scans historical conversations.
    'enabled' => env('WORK_FOLLOWUP_ENABLED', true),
];
