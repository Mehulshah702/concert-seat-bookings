<?php

return [
    'hold_seconds' => (int) env('HOLD_SECONDS', 300),
    'max_seats' => (int) env('MAX_SEATS', 6),
    // A payment with no answer after this long is resolved with the provider.
    'recover_after_seconds' => (int) env('RECOVER_AFTER_SECONDS', 20),
    'fake_provider_latency_ms' => (int) env('FAKE_PROVIDER_LATENCY_MS', 500),
];
