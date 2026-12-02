<?php

use App\Enums\FileCategory;

return [
    'private_disk' => env('FILES_PRIVATE_DISK', 'local'),
    'public_disk' => env('FILES_PUBLIC_DISK', 'public'),
    'max_upload_kilobytes' => (int) env('FILES_MAX_UPLOAD_KB', 20480),
    'max_image_kilobytes' => (int) env('FILES_MAX_IMAGE_KB', 10240),
    'max_image_dimension' => 6000,
    'max_image_pixels' => 20000000,
    'public_categories' => [
        FileCategory::ShopLogo->value,
        FileCategory::ProductImage->value,
        FileCategory::CategoryImage->value,
    ],
];
