# Guide: how this project is built

Read this to understand or explain the code. The [README](../README.md) covers running it and the design note.

## 1. The idea in one minute

A **hold** is one person's attempt to buy some seats. A seat only remembers its latest hold (`seats.hold_id`). Whether the seat is free, held or sold is always worked out from that hold and the clock:

| The seat's latest hold is | The seat is |
|---|---|
| none, EXPIRED, RELEASED, or ACTIVE past its deadline | Free |
| ACTIVE before its deadline, or PAYING | Held |
| CONFIRMED | Sold |

There is no separate "seat status" column, so nothing can disagree with the hold.

## 2. Structure

```
Browser  public/app.js
   │  JSON over HTTP
Routes   routes/api.php ── IdentifyVisitor (who is this?)
   │
Controllers  check input, choose the HTTP status
   │
HoldService ◀── PaymentService ──▶ PaymentGateway (FakeGateway)
   │                 │
MySQL  row locks, constraints, unique indexes
   ▲
Scheduler  routes/console.php: holds:expire, payments:recover
```

| File | Job |
|---|---|
| `database/migrations/…create_booking_tables.php` | Tables, constraints, and the `hold_states` and `seat_states` views |
| `app/Booking/HoldService.php` | See, hold and release seats |
| `app/Booking/PaymentService.php` | Pay, settle, recover |
| `app/Booking/BookingException.php` | An expected "no", turned into a JSON error |
| `app/Payments/` | The provider interface and a fake provider |
| `app/Http/` | Controllers and the visitor cookie |
| `app/Console/Commands/StressBooking.php` | The concurrency test |
| `public/app.js`, `public/style.css`, `resources/views/booking.blade.php` | The page |
| `tests/Feature/BookingTest.php` | 18 tests |

Tables: `shows`, `seats`, `holds`, `hold_seats` (which seats a hold asked for), `booking_seats` (sold seats), `payments`, and `fake_provider_charges` (the pretend bank's own records).

## 3. How it was built, in order

1. **Database rules first.** The promises are constraints, so a bug in PHP cannot break them.
2. **Holding seats**, the part where people compete.
3. **Paying**, split so that no lock is held while waiting for the bank.
4. **Recovery**, for when the bank's answer is lost.
5. **HTTP API**, a thin layer over the two services.
6. **The page**, which shows server state and never decides anything itself.
7. **Proof:** tests for the rules, then the stress test for real simultaneous requests.

## 4. Features and their logic

### Live seat map
`ShowController::availability` → `HoldService::availability`

The layout (names, prices) rarely changes and is fetched once. The changing part is a string with one letter per seat, such as `FFHS`. The browser asks for it about every 2 seconds, with a random delay so browsers do not ask in step. The server caches it for one second, so a thousand viewers cost one query. It may be slightly old, which is safe because holding always checks the real rows.

### Holding seats
`HoldService::hold` and `claim`

1. Refuse if the sale is not open, the show has started, or more than 6 seats are asked for.
2. If this person already holds exactly these seats, return that hold. This makes retries safe.
3. Check without locks whether a seat is gone. In a rush most requests end here, cheaply.
4. Start a transaction and lock the seat rows in id order. Rivals for the same seat now wait in line.
5. Lock the holds involved, then check again that every seat is free. This second check is the one that counts.
6. Insert the hold, check the seat limit, and point the seats at the hold. Any failure undoes everything.

**Why the fixed lock order?** If Ana locks seat 1 then 2 while Ben locks 2 then 1, each waits for the other forever: a deadlock. When everyone locks in the same order this cannot happen.

**Why `READ COMMITTED`?** By default, MySQL keeps showing a transaction the data as it was at its first read. After waiting for a lock, the second check would then still see the seat as free. `READ COMMITTED` (set in `config/database.php`) makes every query see the latest saved data.

**Why `FORCE INDEX (PRIMARY)`?** MySQL locks rows in the order it reads them. Reading by primary key means locking by id, whatever plan it would have chosen.

### Holds that expire on their own
The `hold_states` view in the migration

Each hold stores `expires_at`. The view compares it with the database clock every time it is read and gives `is_live`, so the seats become free at the deadline with no job running. `holds:expire` runs each minute only to tidy the status column.

### Paying
`PaymentService::pay`

| Step | What happens | Locks held? |
|---|---|---|
| begin | Check the hold is live, set it to PAYING, save a PENDING payment | briefly |
| charge | Call the bank | none |
| settle | Lock the seats, then the hold (the same order as holding). Success: write `booking_seats`, hold becomes CONFIRMED. Declined: hold returns to ACTIVE | briefly |

PAYING cannot expire, so the seats cannot go to someone else while the bank is deciding. After a decline the original deadline still applies, so failing on purpose does not extend a hold.

### Never charging twice
The browser makes one random key per attempt and sends it as `Idempotency-Key`. `UNIQUE (hold_id, idempotency_key)` means a repeat finds the first payment instead of charging again. A second index, `one_good_payment_per_hold`, allows only one pending or successful payment per hold. The payment's own id is the key sent to the bank.

### Recovering lost payments
`PaymentService::recover`, every 10 seconds

If the bank does not answer or the server crashes, the payment stays PENDING and the seats stay reserved. After 20 seconds the job calls `cancel(key)` at the bank, which always gives a final answer:

- the charge had already gone through → the booking is confirmed;
- it had not → it is cancelled for good, so even a late request cannot take money, and the hold returns to ACTIVE with its original deadline.

### Releasing seats
`HoldService::release` sets the hold to RELEASED, which frees its seats at once. It is refused during a payment or after booking.

### Limits per person
`one_open_hold_per_person` is a unique index on person, show and `is_open`. `is_open` is 1 for ACTIVE and PAYING holds and NULL otherwise, and a unique index ignores NULLs, so finished holds do not count. The 6-seat limit counts seats already bought plus the new ones.

### Identity and privacy
`IdentifyVisitor` puts a random id in an HttpOnly cookie, so page scripts cannot read it. Asking for someone else's hold gives the same 404 as a hold that does not exist.

### Clear errors
Expected refusals are `BookingException`s with a code and a message for the customer. A lock wait over 3 seconds becomes `503 BUSY` with `Retry-After`.

### The page
It shows a countdown from a duration sent by the server, so a wrong clock on the device does not matter. Every action locks the buttons, then reloads the true state. A seat you picked but did not hold is dropped with a message if someone else takes it. Seats have spoken labels, and the layout works on phones.

## 5. The safety net

| Promise | In the code | In the database, if the code is wrong |
|---|---|---|
| A seat is sold once | Row lock, then check again | `booking_seats.seat_id` is the primary key |
| One open hold each | `sameOpenHold` | `one_open_hold_per_person` |
| One charge per hold | Idempotency key | `one_good_payment_per_hold` |

## 6. Questions you may be asked

- **Why not Redis locks?** A lock can vanish in a failover, and then two people own one seat. The database keeps the lock and the data together.
- **Why not just check "is it free?" and then update?** Two people can both see "free" before either updates. The lock makes check and update one step.
- **What if the scheduler stops?** Holds still expire on time. Lost payments wait, with their seats reserved, until it runs again.
- **What is the first bottleneck at 500,000 people?** The seat map, solved by a CDN; then the number of simultaneous holds, solved by the waiting room.
- **How do you know it works?** `php artisan booking:stress` sends real simultaneous requests and compares every booking with the bank's records.

## 7. Try it

1. Open the page in a normal and a private window, pick the same seat in both, and hold it in both. One wins.
2. Set `HOLD_SECONDS=15` in `.env`, restart, hold a seat and wait. It goes back on sale.
3. Pay with "Bank reply gets lost". The seats stay reserved, then the booking is confirmed within about 30 seconds.
