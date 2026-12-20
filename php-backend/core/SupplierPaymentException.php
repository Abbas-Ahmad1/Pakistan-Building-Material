<?php
declare(strict_types=1);

namespace App\Core;

/** Expected, user-facing supplier payment failure with an HTTP status. */
class SupplierPaymentException extends \RuntimeException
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

