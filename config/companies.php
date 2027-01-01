<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Creating Companies In The App
    |--------------------------------------------------------------------------
    |
    | When enabled, a signed-in person can create a company from the app and
    | becomes its administrator. The server operator can always create one
    | with "php artisan company:create", whatever is set here.
    |
    */

    'allow_creation' => (bool) env('COMPANY_CREATION_ENABLED', false),

    'max_per_user' => (int) env('COMPANY_CREATION_LIMIT', 5),

];
