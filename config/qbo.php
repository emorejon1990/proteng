<?php

return [
    'enabled' => env('QBO_AUTO_SYNC', false),
    'realm' => (string) env('QBO_SYNC_REALM', ''),
    'batch' => env('QBO_BATCH', 15),
    'overlap' => env('QBO_OVERLAP_SECONDS', 120),
    'full_days' => env('QBO_FULL_DAYS', 7),
    'minutes' => [
        'Customer' => env('QBO_CUSTOMER_MINUTES', 30),
        'Item' => env('QBO_ITEM_MINUTES', 30),
        'Invoice' => env('QBO_INVOICE_MINUTES', 5),
    ],
];
