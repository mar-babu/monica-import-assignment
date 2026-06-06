<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Feature Flag
    |--------------------------------------------------------------------------
    |
    | Enable or disable the background import feature. When disabled, all
    | import API endpoints will return 501 Not Implemented. This allows
    | for instant rollback without code deployment.
    |
    */

    'enabled' => env('FEATURE_BACKGROUND_IMPORT', true),

    /*
    |--------------------------------------------------------------------------
    | Batch Size
    |--------------------------------------------------------------------------
    |
    | The number of rows to process per batch job. Each batch is a separate
    | queue job that updates progress atomically. Tune this based on the
    | complexity of your contact creation logic.
    |
    | 50 rows × ~4ms/row ≈ 200ms per batch job.
    |
    */

    'batch_size' => (int) env('IMPORT_BATCH_SIZE', 50),

    /*
    |--------------------------------------------------------------------------
    | Max File Size (MB)
    |--------------------------------------------------------------------------
    |
    | Maximum allowed file size for CSV uploads in megabytes.
    |
    */

    'max_file_size_mb' => (int) env('IMPORT_MAX_FILE_MB', 10),

    /*
    |--------------------------------------------------------------------------
    | Storage Disk
    |--------------------------------------------------------------------------
    |
    | The filesystem disk to use for storing uploaded import files.
    | For self-hosted: 'local' (default).
    | For production SaaS: 's3'.
    |
    */

    'disk' => env('IMPORT_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Keep Files After Import
    |--------------------------------------------------------------------------
    |
    | Whether to retain the uploaded CSV file after import completes.
    | Set to true for audit/debugging purposes.
    |
    */

    'keep_files' => (bool) env('IMPORT_KEEP_FILES', false),

    /*
    |--------------------------------------------------------------------------
    | Queue Name
    |--------------------------------------------------------------------------
    |
    | The queue name for import batch jobs. Using a dedicated queue isolates
    | import processing from other background jobs (reminders, sync, etc).
    |
    */

    'queue' => env('IMPORT_QUEUE', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Stuck Import Threshold (Minutes)
    |--------------------------------------------------------------------------
    |
    | Imports in "processing" status for longer than this threshold are
    | considered stuck and will be marked as failed by the detection command.
    |
    */

    'stuck_threshold_minutes' => (int) env('IMPORT_STUCK_THRESHOLD_MINUTES', 30),

];
