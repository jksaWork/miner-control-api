<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when an admin tries to delete a customer who still owns miners.
 * The miners must be unassigned first, so no miner is left pointing at a
 * deleted owner. Mapped to HTTP 409 in bootstrap/app.php.
 */
class CustomerHasMinersException extends RuntimeException
{
    /**
     * Create the exception with the public error message.
     */
    public function __construct()
    {
        parent::__construct('This customer still has miners. Unassign them first.');
    }
}
