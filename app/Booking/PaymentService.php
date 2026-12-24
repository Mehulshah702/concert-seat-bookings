<?php

namespace App\Booking;

use App\Payments\ChargeResult;
use App\Payments\PaymentGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Paying for a hold, in three steps:
 *   1. begin  - short transaction: hold becomes PAYING, which can never expire
 *   2. charge - call the provider with no locks and no open transaction
 *   3. settle - short transaction: record the answer
 * If we never learn the answer, the seats stay reserved until recover() finds out.
 */
class PaymentService
{
    public function __construct(private HoldService $holds, private PaymentGateway $gateway) {}

    /** @return array{0: string, 1: array} payment status and the hold */
    public function pay(string $userId, string $holdId, string $idempotencyKey, string $token): array
    {
        [$payment, $isNew] = $this->begin($userId, $holdId, $idempotencyKey);

        if ($isNew) {
            try {
                $result = $this->gateway->charge($payment->id, $payment->amount, $token);
                $this->settle($payment->id, $result);
            } catch (Throwable $e) {
                // Unknown outcome: money may or may not have moved. Stay PENDING; recover() decides.
                Log::warning("Payment {$payment->id} has no known result yet: {$e->getMessage()}");
            }
        }

        return [DB::scalar('SELECT status FROM payments WHERE id = ?', [$payment->id]), $this->holds->view($holdId)];
    }

    private function begin(string $userId, string $holdId, string $key): array
    {
        return DB::transaction(function () use ($userId, $holdId, $key) {
            $hold = $this->holds->lockOwn($userId, $holdId);

            $earlier = DB::selectOne('SELECT * FROM payments WHERE hold_id = ? AND idempotency_key = ?', [$holdId, $key]);
            if ($earlier) {
                return [$earlier, false]; // repeat click or network retry: never charge again
            }
            if ($hold->status === 'PAYING') {
                throw new BookingException(409, 'PAYMENT_IN_PROGRESS', 'A payment for these seats is already in progress.');
            }
            if ($hold->status === 'CONFIRMED') {
                throw new BookingException(409, 'ALREADY_BOOKED', 'These seats are already booked.');
            }
            // Checked after the lock, using the database clock.
            if (! DB::scalar('SELECT is_live FROM hold_states WHERE id = ?', [$holdId])) {
                throw new BookingException(410, 'HOLD_EXPIRED', 'Your hold ended, so you have not been charged. Please pick seats again.');
            }

            DB::update("UPDATE holds SET status = 'PAYING' WHERE id = ?", [$holdId]);
            $payment = (object) ['id' => (string) Str::uuid(), 'amount' => $hold->amount];
            DB::insert("INSERT INTO payments (id, hold_id, idempotency_key, amount, status) VALUES (?,?,?,?,'PENDING')",
                [$payment->id, $holdId, $key, $payment->amount]);

            return [$payment, true];
        }, attempts: 3);
    }

    /** Records a final answer. Safe to call more than once. */
    public function settle(string $paymentId, ChargeResult $result): void
    {
        DB::transaction(function () use ($paymentId, $result) {
            $holdId = DB::scalar('SELECT hold_id FROM payments WHERE id = ?', [$paymentId]);
            // Seats first, like claim(). Inserting booking_seats locks them anyway (foreign key),
            // and doing that after the hold would be the wrong order and could deadlock.
            $this->holds->lockSeats(array_column(DB::select('SELECT seat_id FROM hold_seats WHERE hold_id = ?', [$holdId]), 'seat_id'));
            DB::select('SELECT 1 FROM holds WHERE id = ? FOR UPDATE', [$holdId]);
            $changed = DB::update("UPDATE payments SET status = ?, provider_ref = ? WHERE id = ? AND status = 'PENDING'",
                [$result->status, $result->ref, $paymentId]);
            if (! $changed) {
                return; // already settled
            }
            if ($result->status === 'SUCCEEDED') {
                DB::insert('INSERT INTO booking_seats (seat_id, hold_id) SELECT seat_id, hold_id FROM hold_seats WHERE hold_id = ?', [$holdId]);
                DB::update("UPDATE holds SET status = 'CONFIRMED' WHERE id = ?", [$holdId]);
            } else {
                // Back to ACTIVE with the ORIGINAL deadline, so failed payments cannot stretch a hold.
                DB::update("UPDATE holds SET status = 'ACTIVE' WHERE id = ?", [$holdId]);
            }
        }, attempts: 3);
    }

    /** Resolves payments whose answer never came back: timeouts and crashes in the middle of pay(). */
    public function recover(): int
    {
        $stuck = DB::select("SELECT id FROM payments WHERE status = 'PENDING' AND created_at <= NOW(6) - INTERVAL ? SECOND ORDER BY created_at LIMIT 100",
            [config('booking.recover_after_seconds')]);
        $done = 0;
        foreach ($stuck as $payment) {
            try {
                $this->settle($payment->id, $this->gateway->cancel($payment->id));
                $done++;
            } catch (Throwable $e) {
                Log::error("Recovering payment {$payment->id} failed, will retry: {$e->getMessage()}"); // seats stay reserved
            }
        }

        return $done;
    }
}
