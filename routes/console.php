<?php

use Illuminate\Support\Facades\Schedule;

// Production runs the scheduler with one cron entry:  * * * * * php artisan schedule:run
// Locally (Docker "scheduler" service):                php artisan schedule:work

// Queue one status poll per miner. withoutOverlapping: a slow round never starts twice.
// onOneServer: with several app servers, only one of them dispatches the round (lock in the shared cache).
Schedule::command('miners:poll')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Deletes tokens that expired more than 24h ago (access tokens live 15 min, refresh tokens 7 days).
Schedule::command('sanctum:prune-expired --hours=24')->daily();
