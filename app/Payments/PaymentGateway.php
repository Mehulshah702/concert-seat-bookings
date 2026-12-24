<?php

namespace App\Payments;

interface PaymentGateway
{
    /**
     * Charging the same key twice takes money once and returns the first answer.
     *
     * @throws \Throwable when the outcome is unknown (timeout, lost connection)
     */
    public function charge(string $key, int $amount, string $token): ChargeResult;

    /**
     * Gets the final answer for a key. If it was never charged it is cancelled for good,
     * so a charge that arrives late cannot take money.
     */
    public function cancel(string $key): ChargeResult;
}
