<?php

return [
    'enabled' => env('PLAID_SANDBOX_ENABLED', false),
    'site_id' => env('PLAID_SANDBOX_SITE_ID'),
    'project_id' => env('PLAID_SANDBOX_PROJECT_ID'),
    'client_id' => env('PLAID_CLIENT_ID'),
    'secret' => env('PLAID_SANDBOX_SECRET'),
];
