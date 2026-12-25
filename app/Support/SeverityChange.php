<?php

namespace App\Support;

/**
 * A severity moving from one value to another, recorded on a ticket event.
 * (Introduce Parameter Object: replaces a loose [from, to] array.)
 */
final class SeverityChange
{
    public function __construct(
        public readonly ?string $from,
        public readonly ?string $to,
    ) {
    }
}
