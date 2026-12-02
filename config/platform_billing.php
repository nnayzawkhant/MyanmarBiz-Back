<?php

return [
    'payment_methods' => [
        [
            'code' => 'kbzpay',
            'name' => 'KBZPay',
            'account_name' => env('PLATFORM_KBZPAY_ACCOUNT_NAME'),
            'account_number' => env('PLATFORM_KBZPAY_ACCOUNT_NUMBER'),
        ],
    ],
];
