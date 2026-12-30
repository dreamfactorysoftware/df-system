<?php

return [
    // Record who changed APIs, keys, roles, limits, users and settings (system_change_log table).
    'enabled'        => env('DF_CHANGE_LOG_ENABLED', true),
    // Days a recorded change is kept. 0 keeps every change.
    'retention_days' => (int)env('DF_CHANGE_LOG_RETENTION_DAYS', 400),
];
