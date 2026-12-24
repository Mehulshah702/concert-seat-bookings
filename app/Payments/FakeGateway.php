<?php

namespace App\Payments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stands in for Razorpay or Stripe. Test cards:
 *   tok_ok, tok_decline, tok_timeout (money is taken but the reply is lost)
 */
class FakeGateway implements PaymentGateway
{
    public function charge(string $key, int $amount, string $token): ChargeResult
    {
        Sleep::for(config('booking.fake_provider_latency_ms'))->milliseconds();
        $result = $this->record($key, $amount, $token === 'tok_decline' ? 'DECLINED' : 'SUCCEEDED');
        if ($token === 'tok_timeout') {
            throw new RuntimeException('Payment provider: connection lost.');
        }

        return $result;
    }

    public function cancel(string $key): ChargeResult
    {
        return $this->record($key, 0, 'CANCELLED');
    }

    /** The first write for a key wins; everyone then reads the same row. */
    private function record(string $key, int $amount, string $status): ChargeResult
    {
        DB::insert('INSERT INTO fake_provider_charges (charge_key, amount, status, ref) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE charge_key = charge_key',
            [$key, $amount, $status, 'pay_'.Str::uuid()]);
        $row = DB::selectOne('SELECT status, ref FROM fake_provider_charges WHERE charge_key = ?', [$key]);

        return new ChargeResult($row->status, $row->ref);
    }
}
