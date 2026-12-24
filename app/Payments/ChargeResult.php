<?php

namespace App\Payments;

/** A final answer from the provider: SUCCEEDED, DECLINED or CANCELLED. */
final readonly class ChargeResult
{
    public function __construct(public string $status, public string $ref) {}
}
