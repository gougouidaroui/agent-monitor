<?php

use Illuminate\Support\Facades\Schedule;

// Run the scheduler with:  php artisan schedule:work   (dev)   or cron `* * * * * php artisan schedule:run` (prod)
Schedule::command('lanmon:mark-offline')->everyMinute()->withoutOverlapping();
Schedule::command('lanmon:evaluate-alerts')->everyMinute()->withoutOverlapping();
Schedule::command('lanmon:expire-commands')->everyMinute()->withoutOverlapping();
Schedule::command('lanmon:rollup')->hourlyAt(5)->withoutOverlapping();
Schedule::command('lanmon:prune')->dailyAt('03:30')->withoutOverlapping();
