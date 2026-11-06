<?php

/*
|--------------------------------------------------------------------------
| Cross-origin requests
|--------------------------------------------------------------------------
| In production the React site and this API live at different addresses
| (for example the site on Cloudflare Pages and the API on Laravel Cloud),
| so the browser only allows the site to call the API if it is listed here.
|
| Set CORS_ALLOWED_ORIGINS to the exact address(es) of the site, comma
| separated, with no trailing slash:
|
|   CORS_ALLOWED_ORIGINS=https://play.example.com,https://example-web.pages.dev
|
| Local development does not need this: the Vite dev server proxies /api.
| The app uses bearer tokens, not cookies, so credentials stay switched off.
*/

return [
    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173'))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 600,

    'supports_credentials' => false,
];
