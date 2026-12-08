<?php

return [

    'default' => env('FILESYSTEM_DISK', 'local'),

    // Disk used for vehicle images (S3-compatible, private bucket).
    'vehicle_image_disk' => env('VEHICLE_IMAGE_DISK', 'vehicle_images'),

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
        ],

        // S3-compatible object storage (RustFS locally). Verified against RustFS only,
        // not against a deployed AWS S3 bucket. Objects are never public: they are
        // streamed through the API (GET /api/cars/{car}/image).
        'vehicle_images' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'bucket' => env('AWS_BUCKET', 'fleetrent-vehicle-images'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => (bool) env('AWS_USE_PATH_STYLE_ENDPOINT', true),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
