<?php

return [
    // Access requires an explicitly configured allowlist; a role alone never grants access.
    'allowed_emails' => array_filter(array_map('trim', explode(',', (string) env('DOTS_ALLOWED_EMAILS', '')))),
    'url' => env('DOTS_URL', 'https://chatgpt.com/dots/01a1097d-4f09-71e0-b479-542efd9860ea'),
];
