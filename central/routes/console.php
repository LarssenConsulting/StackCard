<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('discover:prune-snapshots')->dailyAt('03:00');
Schedule::command('discover:check-docker-images')->hourly()->withoutOverlapping();
// Queued jobs (AI reviews) without a resident worker: the cron that runs the scheduler empties the queue.
Schedule::command('queue:work --stop-when-empty --tries=1 --timeout=840')->everyMinute()->withoutOverlapping(20)->runInBackground();
