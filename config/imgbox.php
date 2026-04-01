<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Log HTTP requests
    |--------------------------------------------------------------------------
    |
    | When true, each request is logged with error_log() (same idea as imgbox-js console).
    |
    */
    'logger' => env('IMGBOX_LOGGER', false),
];
