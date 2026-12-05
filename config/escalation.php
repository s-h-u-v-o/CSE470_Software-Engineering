<?php

return [
    // F19: who receives an SLA breach, in order. Level 1 is the first entry.
    'chain' => ['supervisor', 'administrator'],

    // An unacknowledged escalation moves up one level after this many minutes,
    // as long as the clock is still running and breached.
    'step_minutes' => (int) env('ESCALATION_STEP_MINUTES', 60),
];
