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

    /*
    |--------------------------------------------------------------------------
    | Console Connections
    |--------------------------------------------------------------------------
    |
    | Where the relay listens for operators' browsers, and the address the
    | browsers use. In production nginx passes /console on the app's own
    | address to the relay, which is what an empty public URL means.
    |
    */

    'listen' => env('RELAY_LISTEN', '127.0.0.1:6006'),

    'public_url' => env('RELAY_PUBLIC_URL') ?: null,

];
