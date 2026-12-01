<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a pool-change confirmation code can't be used: it is wrong,
 * expired, already used or cancelled.
 *
 * One message for every case, so a caller can't learn which check failed.
 * Mapped to HTTP 422 in bootstrap/app.php.
 */
class InvalidConfirmationCodeException extends RuntimeException
{
    /**
     * Create the exception with the public error message.
     */
    public function __construct()
    {
        parent::__construct('The confirmation code is invalid or has expired.');
    }
}
