<?php

namespace App\Booking;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An expected "no", shown to the customer. Laravel calls render() on its own. */
class BookingException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function report(): bool
    {
        return true; // handled: do not fill the log with sold-out seats
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->error, 'message' => $this->getMessage(), ...$this->extra], $this->status);
    }
}
