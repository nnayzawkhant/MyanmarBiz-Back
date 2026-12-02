<?php

return [
    'platform_domain' => env('PLATFORM_DOMAIN', 'myanmarbiz.com'),
    'admin_subdomain' => env('ADMIN_SUBDOMAIN', 'admin'),
    'allow_localhost_single_shop' => (bool) env(
        'TENANCY_LOCALHOST_SINGLE_SHOP',
        in_array(env('APP_ENV', 'production'), ['local', 'testing'], true),
    ),
    'allow_public_localhost_single_shop' => (bool) env(
        'TENANCY_PUBLIC_LOCALHOST_SINGLE_SHOP',
        env('APP_ENV', 'production') === 'local',
    ),
    'allow_platform_single_shop' => (bool) env('TENANCY_PLATFORM_SINGLE_SHOP', true),
];
