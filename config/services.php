<?php

declare(strict_types=1);

return [
    'gotenberg' => [
        'url' => env('GOTENBERG_URL'),
        'basic_auth_username' => env('GOTENBERG_BASIC_AUTH_USERNAME'),
        'basic_auth_password' => env('GOTENBERG_BASIC_AUTH_PASSWORD'),
    ],
    'kimai' => [
        'url' => env('KIMAI_BASE_URL'),
        'token' => env('KIMAI_API_TOKEN'),
    ],
];
