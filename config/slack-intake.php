<?php

// Original-only pilot. Separate user consent from the outbound Slack bot.
// These values deliberately authorize one owner, workspace and one-to-one DM.
return [
    'enabled' => (bool) env('SLACK_INTAKE_ENABLED', false),
    'owner_user_id' => (int) env('SLACK_INTAKE_OWNER_USER_ID', 0),
    'team_id' => env('SLACK_INTAKE_TEAM_ID'),
    'user_id' => env('SLACK_INTAKE_USER_ID'),
    'peer_user_id' => env('SLACK_INTAKE_PEER_USER_ID'),
    'channel_id' => env('SLACK_INTAKE_CHANNEL_ID'),
    'user_token' => env('SLACK_INTAKE_USER_TOKEN'),
];
