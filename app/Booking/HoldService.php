<?php

namespace App\Booking;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeing, holding and releasing seats.
 *
 * Every transaction takes row locks in the same order: seats (by id), then holds (by id),
 * then payments, so two requests do not wait for each other in a circle. If MySQL still
 * reports a deadlock, the transaction is rolled back and tried again.
 *
 * This relies on READ COMMITTED (config/database.php): after waiting for a lock, the next
 * query must see what the other request just saved. MySQL's default would show old data.
 */
class HoldService
{
    public function show(int $showId): object
    {
        return DB::selectOne('SELECT *, on_sale_at <= NOW(6) AS opened, starts_at <= NOW(6) AS closed
            FROM shows WHERE id = ?', [$showId])
            ?? throw new BookingException(404, 'SHOW_NOT_FOUND', 'No such show.');
    }

    public function layout(int $showId): array
    {
        $show = $this->show($showId);

        return [
            'id' => $show->id, 'name' => $show->name, 'venue' => $show->venue,
            'startsAt' => Carbon::parse($show->starts_at, 'UTC')->toIso8601ZuluString(), 'maxSeats' => config('booking.max_seats'),
            'seats' => DB::select('SELECT id, section, `row`, number, price FROM seats WHERE show_id = ? ORDER BY id', [$showId]),
        ];
    }

    /** One letter per seat in id order: F(ree), H(eld), S(old). 50,000 seats is 50 KB before gzip. */
    public function availability(int $showId): string
    {
        $this->show($showId);

        // Joined here, not with GROUP_CONCAT: MySQL silently cuts that off at 1,024 characters by default.
        return implode('', array_column(DB::select('SELECT state FROM seat_states WHERE show_id = ? ORDER BY id', [$showId]), 'state'));
    }

    /** Holds all the seats or none of them. */
    public function hold(string $userId, int $showId, array $seatIds): array
    {
        $show = $this->show($showId);
        if (! $show->opened) {
            throw new BookingException(403, 'NOT_ON_SALE', 'Booking has not opened yet.');
        }
        if ($show->closed) {
            throw new BookingException(403, 'SALE_CLOSED', 'Booking for this show has closed.');
        }
        if (count($seatIds) > config('booking.max_seats')) {
            throw $this->tooMany();
        }
        if ($existing = $this->sameOpenHold($userId, $showId, $seatIds)) {
            return $existing; // network retry
        }
        // Cheap early exit without locks. In a rush, most requests want a seat that is gone.
        $this->rejectTaken($seatIds);

        try {
            return DB::transaction(fn () => $this->claim($userId, $showId, $seatIds), attempts: 3);
        } catch (BookingException|UniqueConstraintViolationException $e) {
            // A double click: the twin request won the race, so give both the same answer.
            if ($existing = $this->sameOpenHold($userId, $showId, $seatIds)) {
                return $existing;
            }
            throw $e instanceof BookingException ? $e : $this->alreadyHolding();
        }
    }

    private function claim(string $userId, int $showId, array $seatIds): array
    {
        // 1. Lock the seats. Rivals for the same seat queue here, one at a time.
        $seats = $this->lockSeats($seatIds);
        if (count($seats) !== count($seatIds) || array_filter($seats, fn ($s) => $s->show_id !== $showId)) {
            throw new BookingException(404, 'SEAT_NOT_FOUND', 'One of those seats does not exist.');
        }

        // 2. Lock the holds involved: whoever had these seats, and my own open hold.
        //    If I open another hold in between, the unique index in step 4 refuses this one.
        $mine = array_column(DB::select('SELECT id FROM holds WHERE show_id = ? AND user_id = ? AND is_open = 1', [$showId, $userId]), 'id');
        $involved = array_values(array_unique(array_filter([...array_column($seats, 'hold_id'), ...$mine])));
        if ($involved) {
            DB::select("SELECT id FROM holds FORCE INDEX (PRIMARY) WHERE id IN ({$this->marks($involved)}) ORDER BY id FOR UPDATE", $involved);
        }

        // 3. Only now, with everything locked, decide. A new statement sees the latest data.
        $this->rejectTaken($seatIds);
        if ($involved) {
            DB::update("UPDATE holds SET status = 'EXPIRED' WHERE id IN ({$this->marks($involved)}) AND status = 'ACTIVE' AND expires_at <= NOW(6)", $involved);
        }

        // 4. Create the hold. The unique index refuses a second open hold.
        $holdId = (string) Str::uuid();
        DB::insert("INSERT INTO holds (id, show_id, user_id, status, amount, expires_at) VALUES (?,?,?,'ACTIVE',?, NOW(6) + INTERVAL ? SECOND)",
            [$holdId, $showId, $userId, array_sum(array_column($seats, 'price')), config('booking.hold_seconds')]);

        // Counted after the insert: from here on no other hold of mine can become a booking.
        $owned = DB::scalar("SELECT count(*) FROM booking_seats b JOIN holds h ON h.id = b.hold_id WHERE h.show_id = ? AND h.user_id = ?", [$showId, $userId]);
        if ($owned + count($seatIds) > config('booking.max_seats')) {
            throw $this->tooMany(); // rolls everything back
        }

        DB::table('hold_seats')->insert(array_map(fn ($id) => ['hold_id' => $holdId, 'seat_id' => $id], $seatIds));
        DB::update("UPDATE seats SET hold_id = ? WHERE id IN ({$this->marks($seatIds)})", [$holdId, ...$seatIds]);

        return $this->view($holdId);
    }

    public function release(string $userId, string $holdId): array
    {
        return DB::transaction(function () use ($userId, $holdId) {
            $hold = $this->lockOwn($userId, $holdId);
            if ($hold->status === 'PAYING') {
                throw new BookingException(409, 'PAYMENT_IN_PROGRESS', 'A payment for these seats is in progress.');
            }
            if ($hold->status === 'CONFIRMED') {
                throw new BookingException(409, 'ALREADY_BOOKED', 'These seats are already booked.');
            }
            // The seats are free the moment the hold stops being live.
            DB::update("UPDATE holds SET status = 'RELEASED' WHERE id = ? AND status = 'ACTIVE'", [$holdId]);

            return $this->view($holdId);
        });
    }

    /** Housekeeping only: an expired hold already counts as free everywhere. */
    public function expireOld(): int
    {
        $old = DB::select("SELECT id FROM holds WHERE status = 'ACTIVE' AND expires_at <= NOW(6) LIMIT 1000");

        // One at a time, so this never holds two locks and cannot deadlock with a customer.
        return array_sum(array_map(fn ($h) => DB::update(
            "UPDATE holds SET status = 'EXPIRED' WHERE id = ? AND status = 'ACTIVE' AND expires_at <= NOW(6)", [$h->id]), $old));
    }

    public function mine(string $userId, int $showId): array
    {
        $this->show($showId);
        $rows = DB::select('SELECT id FROM hold_states WHERE show_id = ? AND user_id = ? AND is_live ORDER BY created_at', [$showId, $userId]);
        $views = array_map(fn ($h) => $this->view($h->id), $rows);

        return [
            'hold' => collect($views)->first(fn ($v) => $v['status'] !== 'CONFIRMED'),
            'bookings' => collect($views)->where('status', 'CONFIRMED')->values()->all(),
        ];
    }

    public function get(string $userId, string $holdId): array
    {
        $view = $this->view($holdId, $userId);

        return $view ?? throw $this->notFound();
    }

    public function view(string $holdId, ?string $userId = null): ?array
    {
        $h = DB::selectOne("SELECT h.*, CASE WHEN h.status = 'ACTIVE' AND NOT h.is_live THEN 'EXPIRED' ELSE h.status END AS real_status,
                GREATEST(0, TIMESTAMPDIFF(MICROSECOND, NOW(6), h.expires_at) DIV 1000) AS expires_in_ms,
                (SELECT provider_ref FROM payments WHERE hold_id = h.id AND status = 'SUCCEEDED') AS payment_ref
            FROM hold_states h WHERE h.id = ?", [$holdId]);
        if (! $h || ($userId !== null && $h->user_id !== $userId)) {
            return null;
        }

        return [
            'id' => $h->id, 'showId' => $h->show_id, 'status' => $h->real_status, 'amount' => $h->amount,
            'seatIds' => array_column(DB::select('SELECT seat_id FROM hold_seats WHERE hold_id = ? ORDER BY seat_id', [$holdId]), 'seat_id'),
            // A duration, so a wrong clock on the customer's device does not matter.
            'expiresInMs' => $h->real_status === 'ACTIVE' ? $h->expires_in_ms : null,
            'paymentRef' => $h->payment_ref,
        ];
    }

    /** Must run inside a transaction. Same answer for "missing" and "not yours", so ids cannot be probed. */
    public function lockOwn(string $userId, string $holdId): object
    {
        return DB::selectOne('SELECT * FROM holds WHERE id = ? AND user_id = ? FOR UPDATE', [$holdId, $userId])
            ?? throw $this->notFound();
    }

    /** Must run inside a transaction. FORCE INDEX: MySQL locks rows in the order it reads them, so read by id. */
    public function lockSeats(array $seatIds): array
    {
        return DB::select("SELECT id, show_id, price, hold_id FROM seats FORCE INDEX (PRIMARY) WHERE id IN ({$this->marks($seatIds)}) ORDER BY id FOR UPDATE", $seatIds);
    }

    private function sameOpenHold(string $userId, int $showId, array $seatIds): ?array
    {
        $open = $this->mine($userId, $showId)['hold'];
        if (! $open) {
            return null;
        }
        sort($seatIds);

        return $open['seatIds'] === $seatIds ? $open : throw $this->alreadyHolding();
    }

    private function rejectTaken(array $seatIds): void
    {
        $taken = array_column(DB::select("SELECT id FROM seat_states WHERE id IN ({$this->marks($seatIds)}) AND state <> 'F' ORDER BY id", $seatIds), 'id');
        if ($taken) {
            throw new BookingException(409, 'SEATS_TAKEN', 'Someone else just took one of those seats.', ['seatIds' => $taken]);
        }
    }

    /** "?,?,?" for an IN list. */
    private function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private function tooMany(): BookingException
    {
        return new BookingException(409, 'TOO_MANY_SEATS', 'You can buy at most '.config('booking.max_seats').' seats per show.');
    }

    private function alreadyHolding(): BookingException
    {
        return new BookingException(409, 'ALREADY_HOLDING', 'Pay for or release the seats you already hold first.');
    }

    private function notFound(): BookingException
    {
        return new BookingException(404, 'HOLD_NOT_FOUND', 'No such hold.');
    }
}
