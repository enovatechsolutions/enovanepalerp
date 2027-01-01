<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The addresses of the proxies or load balancers in front of this server,
    | separated by commas, or "*" when every request comes through one. Only
    | these may say who the visitor is. Leave it empty without a proxy: any
    | visitor could otherwise choose an address and avoid the rate limits.
    |
    */

    'proxies' => env('TRUSTED_PROXIES') ?: [],

];
