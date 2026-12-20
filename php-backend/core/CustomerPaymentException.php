<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Expected, user-facing payment failure with an HTTP status code.
 * Controllers translate this into the standard JSON error response.
 */
class CustomerPaymentException extends \RuntimeException
{
    public function __construct(string $message, private int $status = 422)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}

