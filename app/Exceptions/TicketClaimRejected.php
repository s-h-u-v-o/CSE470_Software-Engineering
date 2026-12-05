<?php

namespace App\Exceptions;

/** F17: a claim lost the race or the ticket is not claimable. The message says why. */
class TicketClaimRejected extends TicketWorkflowException
{
}
