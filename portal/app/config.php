<?php
// ------------------------------------------------------------------
// Processing Team Portal — settings
// Fill in the database details from cPanel > MySQL Databases.
// ------------------------------------------------------------------

return [
    'db_host' => 'localhost',
    'db_name' => 'CHANGE_ME_database_name',
    'db_user' => 'CHANGE_ME_database_user',
    'db_pass' => 'CHANGE_ME_database_password',

    // Name shown in the header of every portal.
    'app_name' => 'ScholarshipHive Edutancy',

    // Leave empty to detect automatically. If the portal lives in a
    // sub-folder and links break, set it, e.g. '/portal'.
    'base_url' => '',

    // Sign staff out after this many minutes without activity.
    'idle_warning_minutes' => (int)(getenv('IDLE_WARNING_MINUTES') ?: 15),
    'idle_logout_minutes'  => (int)(getenv('IDLE_LOGOUT_MINUTES') ?: 20),
    'idle_minutes'         => (int)(getenv('IDLE_LOGOUT_MINUTES') ?: 20),

    // Pending logic thresholds (in hours)
    'pending_grace_hours'    => (int)(getenv('PENDING_GRACE_HOURS') !== false ? getenv('PENDING_GRACE_HOURS') : 0),
    'pending_reminder_hours' => (int)(getenv('PENDING_REMINDER_HOURS') ?: 48),

    // Secret header token for the cron endpoint (X-Cron-Secret). Only from the CRON_SECRET environment variable:
    // with no value, calls over the web are refused (the command-line cron run does not need it).
    'cron_secret' => (string)(getenv('CRON_SECRET') ?: ''),

    // Proxies whose X-Forwarded-For header is trusted for the visitor's real address (comma-separated IPs or CIDR).
    // From TRUSTED_PROXIES; on Railway the default is Railway's own proxy range. Empty = never trust the header.
    'trusted_proxies' => (string)(getenv('TRUSTED_PROXIES') ?: ((getenv('RAILWAY_ENVIRONMENT') || getenv('RAILWAY_PROJECT_ID')) ? '100.64.0.0/10' : '')),

    // Failed sign-ins allowed per 15 minutes (per username and per IP).
    'max_attempts' => 8,

    'timezone' => 'Asia/Karachi',

    // Keep false on the live site. True shows PHP errors on screen.
    'debug' => false,
];
