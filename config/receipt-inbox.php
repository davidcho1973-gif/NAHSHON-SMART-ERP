<?php

return [
    // Enable only after both dedicated receipt queue commands are configured as
    // supervised background processes. Other deployments retain finite workers.
    'supervised_workers' => (bool) env('RECEIPT_INBOX_SUPERVISED_WORKERS', false),
];
