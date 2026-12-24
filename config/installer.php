<?php

return [
    'env_path' => base_path('.env'),
    'installed_path' => storage_path('installed'),
    'setup_lock_path' => storage_path('installer-setup-lock'),
    'in_progress_path' => storage_path('installer-in-progress'),
    'setup_token_path' => storage_path('installer-setup-token'),
    'setup_token_ttl' => 3600,
    'setup_token' => env('INSTALLER_SETUP_TOKEN'),
    'setup_open' => filter_var(env('INSTALLER_SETUP_OPEN', false), FILTER_VALIDATE_BOOLEAN),
    'allow_remote_db' => (bool) env('INSTALLER_ALLOW_REMOTE_DB', false),
];
