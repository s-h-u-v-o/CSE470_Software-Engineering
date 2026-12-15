<?php

return [
    // F21: a vendor needs at least this many finished visits (resolved or not
    // resolved) before the scorecard shows rates or ranks it. Smaller samples
    // are reported as "insufficient data" with their raw counts.
    'min_sample' => (int) env('VENDOR_SCORECARD_MIN_SAMPLE', 5),
];
