<?php

namespace App\Console\Commands;

use App\Services\ReminderService;
use Illuminate\Console\Command;

class GenerateRemindersCommand extends Command
{
    protected $signature = 'reminders:generate';

    protected $description = 'Create deduplicated in-app reminders for due maintenance and breached SLA clocks.';

    public function handle(ReminderService $reminders): int
    {
        $created = $reminders->sweepAll();
        $this->info("{$created} reminder(s) created.");

        return self::SUCCESS;
    }
}
