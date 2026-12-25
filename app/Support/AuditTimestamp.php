<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** The one timestamp format used in audit payloads: UTC, whole seconds, e.g. 2026-12-15T09:00:00Z. */
final class AuditTimestamp
{
    public static function format(?CarbonInterface $time): ?string
    {
        return $time?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
