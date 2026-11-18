<?php

/*
|--------------------------------------------------------------------------
| Public product demos (RELEASE-2)
|--------------------------------------------------------------------------
|
| "/demo/{product}" on the platform's address. Which product opens which demo
| company is data (platform_demos, made by `php artisan demo:prepare` or the
| installer's "demo data" choice); demo accounts are read-only.
|
*/

return [
    // Times one visitor (address) may enter a demo a minute.
    'per_minute' => (int) env('DEMO_PER_MINUTE', 10),
];
