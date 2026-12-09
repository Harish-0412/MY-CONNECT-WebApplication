<?php

return [
    'index_key' => env('CRM_PHONE_INDEX_KEY'),
    'index_version' => (int) env('CRM_PHONE_INDEX_VERSION', 1),
    'import_max_bytes' => (int) env('CRM_IMPORT_MAX_BYTES', 2_097_152),
    'import_max_rows' => (int) env('CRM_IMPORT_MAX_ROWS', 1000),
    'import_expiry_hours' => (int) env('CRM_IMPORT_EXPIRY_HOURS', 24),
    'privacy_sla_days' => (int) env('CRM_PRIVACY_SLA_DAYS', 30),
];
