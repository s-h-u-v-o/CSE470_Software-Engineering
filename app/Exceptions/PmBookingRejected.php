<?php

namespace App\Exceptions;

use RuntimeException;

/** F15: a booking or reschedule broke a rule (conflict, skill, roster, window, time). */
class PmBookingRejected extends RuntimeException
{
}
