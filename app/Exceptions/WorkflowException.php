<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a business rule of the exception lifecycle is violated
 * (invalid state transition, self-approval, missing controls, ...).
 *
 * Rendered as a flash error + redirect back for web requests and as a
 * 422 JSON payload for API requests, instead of a 500 error page.
 */
class WorkflowException extends RuntimeException
{
}
