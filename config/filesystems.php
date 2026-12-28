<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // Off: nothing issues temporary URLs for this disk, and serving it would register
            // signed GET and PUT storage/{path} routes over a root that holds the OAuth signing
            // keys (storage/app/private/oauth), guarded only by APP_KEY.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // Private SVC documents. This root is mirrored from authoritative web1
        // storage into ~/proj/x-data/svc and must remain excluded from deploy rsync.
        'svc_files' => [
            'driver' => 'local',
            'root' => env('SVC_FILESYSTEM_ROOT') ?: storage_path('app/private/svc-blobs'),
            'serve' => false,
            'throw' => true,
            'report' => true,
        ],

        // Client request files (docs/client-requests.md, "Files"). Local by default, served
        // only through LocalDirectTransferStore's signed routes, never `serve`d by Laravel.
        // SVC_REQUEST_FILES_STORE=s3 makes it an S3-compatible bucket instead (Cloudflare R2,
        // Garage), presigned by S3DirectTransferStore: docs/runbooks/request-file-storage.md.
        'svc_request_files' => env('SVC_REQUEST_FILES_STORE', 'local') === 's3' ? [
            'driver' => 's3',
            'key' => env('SVC_REQUEST_FILES_KEY'),
            'secret' => env('SVC_REQUEST_FILES_SECRET'),
            'region' => env('SVC_REQUEST_FILES_REGION', 'auto'),
            'bucket' => env('SVC_REQUEST_FILES_BUCKET'),
            'endpoint' => env('SVC_REQUEST_FILES_ENDPOINT'),
            'use_path_style_endpoint' => (bool) env('SVC_REQUEST_FILES_PATH_STYLE', false),
            // The SDK's own default checksums are an AWS extension: send them only where S3 requires one.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            // Storage is called in the request, so an unreachable bucket must not hold a worker.
            // Joining a large file's parts is the slowest call.
            'http' => ['connect_timeout' => 5, 'timeout' => 120],
            'throw' => true,
            'report' => true,
        ] : [
            'driver' => 'local',
            'root' => env('SVC_REQUEST_FILES_ROOT') ?: storage_path('app/private/svc-request-files'),
            'serve' => false,
            'throw' => true,
            'report' => true,
        ],

        // The bucket s3-hls-transcoder writes request videos to, which SVC only reads
        // (docs/runbooks/request-file-video.md). Where it is defaults to where request files
        // are; its key never does, because it needs no more than reading this one bucket.
        'svc_request_videos' => [
            'driver' => 's3',
            'key' => env('SVC_REQUEST_VIDEO_KEY'),
            'secret' => env('SVC_REQUEST_VIDEO_SECRET'),
            'region' => env('SVC_REQUEST_VIDEO_REGION') ?: env('SVC_REQUEST_FILES_REGION', 'auto'),
            'bucket' => env('SVC_REQUEST_VIDEO_BUCKET'),
            'endpoint' => env('SVC_REQUEST_VIDEO_ENDPOINT') ?: env('SVC_REQUEST_FILES_ENDPOINT'),
            'use_path_style_endpoint' => (bool) env('SVC_REQUEST_VIDEO_PATH_STYLE', env('SVC_REQUEST_FILES_PATH_STYLE', false)),
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            // Read while a player waits, so an unreachable bucket fails fast.
            'http' => ['connect_timeout' => 5, 'timeout' => 15],
            'throw' => true,
            'report' => true,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
