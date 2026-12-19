<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('discover:prune-snapshots')->dailyAt('03:00');
Schedule::command('discover:check-docker-images')->hourly()->withoutOverlapping();
