<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Control Channel
    |--------------------------------------------------------------------------
    |
    | The Redis channel the app uses to tell the running relay that something
    | changed, such as an instance that was added or a replaced API token.
    |
    */

    'redis_channel' => env('RELAY_REDIS_CHANNEL', 'console_relay'),

];
