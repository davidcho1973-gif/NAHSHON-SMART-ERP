<?php

return [
    // Exact non-production hosts only; APP_ENV and explicit CLI opt-in are also required.
    'sample_hosts' => array_values(array_filter(array_map(
        static fn ($host) => strtolower(trim($host)),
        explode(',', (string) env('MATERIAL_STOCK_SAMPLE_HOSTS', 'localhost,127.0.0.1,[::1]')),
    ))),
];
