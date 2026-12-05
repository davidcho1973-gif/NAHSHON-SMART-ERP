<?php

return [
    // Explicit synthetic/local fixture only. Production and staging seeds never create an administrator.
    'seed_admin' => (bool) env('SMART_COMPANY_SEED_ADMIN', false),
    'admin_name' => env('SMART_COMPANY_ADMIN_NAME'),
    'admin_email' => env('SMART_COMPANY_ADMIN_EMAIL'),
    'admin_password' => env('SMART_COMPANY_ADMIN_PASSWORD'),
];
