<?php

use Illuminate\Support\Facades\Schedule;

// Fallback for missed webhooks and stalled submissions. Requires `php artisan schedule:work`
// locally (or the scheduler enabled in production).
Schedule::command('generations:reconcile')->everyMinute()->withoutOverlapping();
