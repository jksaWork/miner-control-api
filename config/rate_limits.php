<?php

/*
| Rate limits for the named limiters in AppServiceProvider::configureRateLimiting().
| Requests over a limit get 429 with a Retry-After header.
*/

return [

    // POST /api/admin/login, /api/customer/login
    'login' => [
        'per_account_per_minute' => 8,   // per email + IP: password guessing on one account
        'per_ip_per_minute' => 30,       // per IP: trying many emails from one machine
    ],

    // POST /api/admin/refresh, /api/customer/refresh
    'refresh' => [
        'per_account_per_minute' => 15,  // per token owner
        'per_ip_per_minute' => 450,      // backstop per IP
    ],

    // Pool change request + confirm (shared budget)
    'pool_change' => [
        'per_customer_per_minute' => 8,
        'per_ip_per_minute' => 90,
    ],

    // Pool change request only: how many new codes a customer can get
    'pool_change_request' => [
        'per_customer_per_hour' => 8,
        'per_customer_per_day' => 15,
    ],

];
