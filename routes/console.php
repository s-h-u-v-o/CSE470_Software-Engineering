<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// F19: escalate breached ticket SLA clocks.
Illuminate\Support\Facades\Schedule::command('tickets:escalate')->everyMinute()->withoutOverlapping();

// F27: generate deduplicated in-app reminders for due PM and breached SLA clocks.
Illuminate\Support\Facades\Schedule::command('reminders:generate')->everyFifteenMinutes()->withoutOverlapping();
