<?php

use App\Models\Admin;
use App\Models\Customer;

/*
| Authentication.
|
| The API uses Sanctum personal access tokens (guard "sanctum", see routes/api.php).
| A token belongs to either an Admin or a Customer: two separate tables and
| models with no link between them. The token's ability ("admin" / "customer")
| decides which half of the API it can call.
|
| The providers below tell Laravel where each kind of account lives.
| There is no password reset in this API, so no password broker is configured.
*/

return [

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'customer'),
    ],

    'guards' => [
        'admin' => [
            'driver' => 'session',
            'provider' => 'admins',
        ],

        'customer' => [
            'driver' => 'session',
            'provider' => 'customers',
        ],
    ],

    'providers' => [
        'admins' => [
            'driver' => 'eloquent',
            'model' => Admin::class,
        ],

        'customers' => [
            'driver' => 'eloquent',
            'model' => Customer::class,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
