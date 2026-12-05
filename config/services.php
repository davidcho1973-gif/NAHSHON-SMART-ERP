<?php

return [
    'postmark' => ['key' => env('POSTMARK_API_KEY')],
    'resend' => ['key' => env('RESEND_API_KEY')],
    'ses' => ['key' => env('AWS_ACCESS_KEY_ID'), 'secret' => env('AWS_SECRET_ACCESS_KEY'), 'region' => env('AWS_DEFAULT_REGION', 'us-east-1')],
    'slack' => ['notifications' => ['bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'), 'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL')]],
    'google' => ['client_id' => env('GOOGLE_CLIENT_ID'), 'client_secret' => env('GOOGLE_CLIENT_SECRET'), 'redirect' => env('GOOGLE_REDIRECT_URI'), 'prompt' => env('GOOGLE_AUTH_PROMPT'), 'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth', 'token_url' => 'https://oauth2.googleapis.com/token', 'userinfo_url' => 'https://openidconnect.googleapis.com/v1/userinfo'],
    'microsoft_files' => [
        // Independent personal-account app registration; never reuse or broaden Outlook consent implicitly.
        'client_id' => env('MICROSOFT_FILES_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_FILES_CLIENT_SECRET'),
    ],
    'microsoft_mail' => [
        'tenant' => env('MICROSOFT_MAIL_TENANT_ID', 'organizations'),
        'client_id' => env('MICROSOFT_MAIL_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_MAIL_CLIENT_SECRET'),
        'scopes' => 'openid profile offline_access User.Read Mail.Read',
        'initial_days' => (int) env('MICROSOFT_MAIL_INITIAL_DAYS', 90),
        'max_pages_per_sync' => (int) env('MICROSOFT_MAIL_MAX_PAGES', 4),
    ],
    'gemini' => ['api_key' => env('GEMINI_API_KEY'), 'model' => env('GEMINI_MODEL', 'gemini-2.5-pro'), 'voice_model' => env('GEMINI_VOICE_MODEL', 'gemini-2.5-flash'), 'embed_model' => env('GEMINI_EMBED_MODEL', 'gemini-embedding-001'), 'endpoint' => env('GEMINI_API_ENDPOINT', 'https://generativelanguage.googleapis.com'), 'timeout' => env('GEMINI_TIMEOUT', 30), 'upload_timeout' => env('GEMINI_UPLOAD_TIMEOUT', 120), 'upload_poll_tries' => env('GEMINI_UPLOAD_POLL_TRIES', 20), 'inline_max_bytes' => env('GEMINI_INLINE_MAX_BYTES', 15728640), 'max_attachment_bytes' => env('GEMINI_MAX_ATTACHMENT_BYTES', 52428800)],
    'openai' => ['api_key' => env('OPENAI_API_KEY'), 'model' => env('OPENAI_MODEL', 'gpt-5'), 'chat_model' => env('OPENAI_CHAT_MODEL', 'gpt-6.2-astra'), 'endpoint' => env('OPENAI_API_ENDPOINT', 'https://api.openai.com'), 'timeout' => env('OPENAI_TIMEOUT', 180)],
    'anthropic' => ['api_key' => env('ANTHROPIC_API_KEY'), 'model' => env('ANTHROPIC_MODEL', 'claude-opus-4-8'), 'endpoint' => env('ANTHROPIC_API_ENDPOINT', 'https://api.anthropic.com'), 'version' => env('ANTHROPIC_API_VERSION', '2023-06-01'), 'timeout' => env('ANTHROPIC_TIMEOUT', 180)],
    'webpush' => ['public_key' => env('VAPID_PUBLIC_KEY'), 'private_key' => env('VAPID_PRIVATE_KEY'), 'subject' => env('VAPID_SUBJECT', env('APP_URL', 'https://localhost'))],
    'wbs' => ['ai_engine' => env('WBS_AI_ENGINE')],
    'ai_ocr' => ['engine' => env('AI_OCR_ENGINE')],
];
