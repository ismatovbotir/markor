<?php

// Analytics counters and search console codes: only from .env (Admin → SEO shows them read-only).
// Empty or wrongly formatted = the tag is not rendered. After a change run `php artisan config:cache`.
return [
    'codes' => [
        'google'  => env('GOOGLE_SITE_VERIFICATION'), // Search Console, only the code from content="…"
        'yandex'  => env('YANDEX_VERIFICATION'),      // Yandex Webmaster
        'bing'    => env('BING_SITE_VERIFICATION'),   // Bing Webmaster
        'baidu'   => env('BAIDU_SITE_VERIFICATION'),  // Baidu Webmaster
        'ga4'     => env('GOOGLE_ANALYTICS_ID'),      // G-XXXXXXXXXX
        'metrika' => env('YANDEX_METRICA_ID'),        // counter number
    ],
];
