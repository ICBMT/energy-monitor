<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Energy rollups through the queue
    |--------------------------------------------------------------------------
    |
    | Ingestion writes the hourly/daily energy rollups inside the upload request
    | by default. Set ENERGY_QUEUE_AGGREGATES=true (with a queue worker running)
    | to move that work off the request path for busier deployments.
    |
    */

    'queue_aggregates' => (bool) env('ENERGY_QUEUE_AGGREGATES', false),

    /*
    |--------------------------------------------------------------------------
    | HTTPS
    |--------------------------------------------------------------------------
    |
    | With APP_FORCE_HTTPS=true every plain-HTTP request is redirected (or
    | rejected, for uploads), cookies are marked secure and HSTS is sent.
    | Terminate TLS in front of the app and set TRUSTED_PROXIES to the proxy
    | addresses (or "*") so the app sees the original scheme and client IP.
    | TRUSTED_PROXIES is read in bootstrap/app.php.
    |
    */

    'force_https' => (bool) env('APP_FORCE_HTTPS', false),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Raw measurements older than this many days are deleted by `energy:prune`.
    | Hourly and daily energy rollups are kept, so long-term history survives.
    |
    */

    'retention_days' => (int) env('ENERGY_RETENTION_DAYS', 90),

    'command_retention_days' => (int) env('ENERGY_COMMAND_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    |
    | Number of backups `energy:backup` keeps in storage/app/backups.
    |
    */

    'backup_keep' => (int) env('ENERGY_BACKUP_KEEP', 7),

    /*
    |--------------------------------------------------------------------------
    | Accepted measurement timestamps
    |--------------------------------------------------------------------------
    |
    | Batched uploads may backfill readings for this many days (a bridge that
    | was offline) and may be at most this many seconds ahead of the server
    | clock. Anything outside the window is rejected so a wrong host clock
    | cannot scatter readings across the history.
    |
    */

    'max_backfill_days' => (int) env('ENERGY_MAX_BACKFILL_DAYS', 30),

    'max_future_seconds' => (int) env('ENERGY_MAX_FUTURE_SECONDS', 300),

];
