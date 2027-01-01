<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Running This Server For Paying Companies
    |--------------------------------------------------------------------------
    |
    | When enabled, every company that is created in the app waits until the
    | operator approves it, starts with a free trial and then pays for each
    | month or year. Without a paid period its books can only be read.
    |
    | Leave this off on a server for your own companies. Companies from before
    | it was turned on, and those made with "php artisan company:create", never
    | get an end date. Turning it off again opens all companies to their people.
    |
    */

    'enabled' => (bool) env('CLOUD_ENABLED', false),

    'trial_days' => 30,

];
