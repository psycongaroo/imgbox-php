<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Log HTTP requests
    |--------------------------------------------------------------------------
    |
    | When true, each HTTP request is logged via Laravel's logger at the
    | "error" level (uses the default log channel configured in logging.php).
    |
    */
    'logger' => env('IMGBOX_LOGGER', false),
];
