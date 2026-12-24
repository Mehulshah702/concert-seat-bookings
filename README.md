# Concert Seat Booking

A booking service where people see which seats are free, hold seats for a few minutes, and pay for them. It is built around two promises:

1. **A seat is never sold to two people.**
2. **Nobody pays for a seat they do not get.**

Built with Laravel 12, MySQL and plain JavaScript. [docs/GUIDE.md](docs/GUIDE.md) explains the code feature by feature.

## Run it

You need PHP 8.2+, Composer and MySQL 8.0.16+ or MariaDB 10.4+ (XAMPP includes MariaDB). On Windows with XAMPP:

1. Start **MySQL** in the XAMPP Control Panel.
2. Check that `DB_PORT` in `.env` matches the port shown there (usually 3306). If there is no `.env` yet, copy `.env.example` to `.env`, set the port, and run `php artisan key:generate`.
3. Run `start.bat` and open http://localhost:8000.

To see two people compete, use a normal window and a private window.

<details>
<summary>Other systems</summary>

```bash
composer install
cp .env.example .env && php artisan key:generate   # then set DB_* in .env
php artisan migrate --seed                         # offers to create the database
php artisan schedule:work                          # keep open: background jobs
php artisan serve                                  # in a second terminal
```
</details>

The page offers three test cards: one that works, one that is declined, and one where the bank takes the money but its reply is lost. In the last case the page says "Checking your payment" and the booking is confirmed within about 30 seconds.

## Design note: 50,000 seats, 500,000 people, ten minutes

This is how I would build it at full scale. This repository is the core of it; see [what is built and what is not](#what-is-built-and-what-is-not).

- **Put a waiting room in front.** 500,000 people in ten minutes is over 800 arrivals a second on average, and far more in the first minute. A queue at the edge gives each person a place and a signed pass, and admits them at the rate the booking system has been load-tested to handle. It stops admitting when the show sells out. The database sees a steady flow, not the spike.
- **Serve the seat map from a CDN and let it be about a second old.** 500,000 browsers refreshing every 2 seconds is 250,000 requests a second. The map is the same for everyone: one letter per seat, 50 KB before compression, rebuilt each second and cached at the edge. The map is only a hint; the hold request makes the real decision.
- **Let one MySQL primary decide who owns a seat.** A hold is one short transaction that locks only the seats asked for, in a fixed order, and takes all of them or none. 50,000 rows is small, and buyers of different seats do not block each other. Redis can turn away requests for seats that are clearly gone, but never decides ownership, because a failover could lose a lock and sell a seat twice.
- **Give holds a deadline, not a timer.** Each hold stores when it ends, and every query treats a hold past its deadline as free. Seats return on time even if every background job is down.
- **Never free a seat while a payment is undecided.** Before charging, the hold becomes PAYING, which cannot expire. Every charge has an idempotency key, so a retry cannot charge twice. If the reply is lost, webhooks and a recovery job get a final answer from the provider before the seats are sold or freed. If a provider cannot cancel an unfinished charge, authorize first and capture once the seat is confirmed.
- **Plan for abuse and failure.** Require login before the queue, limit seats per account, and rate limit by account and device. Run stateless app servers in several zones behind a connection pooler, with a synchronous database standby. If the payment provider fails, pause admissions. Alert on hold latency, payments stuck in PAYING, and any difference between successful charges and bookings. Rehearse at full size before the sale.

## How it works

```
          hold              pay                 charge succeeded
  free ─────────▶ ACTIVE ───────▶ PAYING ─────────────────────▶ CONFIRMED (sold)
    ▲              │  ▲              │
    └──────────────┘  └──────────────┘
   expired or released   declined (original deadline kept)
```

| Problem | What happens |
|---|---|
| Many people want one seat at the same moment | They queue on that seat's row lock. The first wins; the rest get `409 SEATS_TAKEN`. |
| One of several seats is taken | The whole hold fails, so nobody is left with half a group. |
| The hold runs out before paying | The seats are free at that instant. Paying is refused before any charge. |
| The hold would run out during payment | PAYING holds do not expire, so the seats wait for the result. |
| Declined card | The person can retry until the original deadline. Failing on purpose does not extend a hold. |
| Double click or network retry | The same hold is returned, and only one charge is made. |
| The bank's reply is lost, or the server crashes while charging | The seats stay reserved until the recovery job gets a final answer. |
| A bug tries to resell a sold seat | The primary key of `booking_seats` refuses it. |

### API

| Request | Result |
|---|---|
| `GET /api/shows/1` | Show details and seat layout |
| `GET /api/shows/1/availability` | `{"seats":"FFHS…"}`, one letter per seat in id order: Free, Held, Sold |
| `GET /api/shows/1/mine` | Your open hold and your bookings |
| `POST /api/shows/1/holds` with `{"seatIds":[1,2]}` | `201` with the hold, or `409` |
| `GET /api/holds/{id}` | The hold's current state |
| `DELETE /api/holds/{id}` | Releases the seats |
| `POST /api/holds/{id}/pay` with `{"token":"tok_ok"}` and an `Idempotency-Key` header | `200` booked, `202` outcome not known yet, `402` declined, `410` hold ended |

Test tokens are `tok_ok`, `tok_decline` and `tok_timeout`. Errors look like `{"error":"SEATS_TAKEN","message":"…"}`. `503 BUSY` means try again.

### Settings (`.env`)

`HOLD_SECONDS` (300), `MAX_SEATS` (6), `RECOVER_AFTER_SECONDS` (20), `FAKE_PROVIDER_LATENCY_MS` (500).

## Tests

The tests use two databases of their own. Create them once with `CREATE DATABASE concert_test; CREATE DATABASE concert_stress;`, then:

```bash
php artisan test             # 18 tests of the rules and the awkward timings
php artisan booking:stress   # real simultaneous HTTP requests, about a minute
```

The stress test starts 8 server processes on its own database. 200 people go for the same seat, then six rounds of 60 people fight over 40 seats with double-clicked payments, declined cards and lost replies. It then compares the bookings with the payment provider's records. A run on a 4-core Windows laptop:

```
200 people wanted seat 1: 1 got it (15.2s)
seats sold: 33
server errors or lost connections           0
seats in two confirmed holds                0
charges without a booking                   0
bookings without exactly one charge         0
payments left unresolved                    0
```

This shows the rules hold under contention. PHP's development server handles one request at a time per process, so it says nothing about how much traffic the design can carry.

## What is built and what is not

- **Built:** seat map, holds, expiry, payment, recovery, the page, the tests.
- **Design note only:** waiting room, CDN, rate limiting, standby database. The map and layout responses already carry cache headers for a CDN, and the app shares one map read per second between all viewers.
- **The payment provider is fake.** A real one implements `PaymentGateway` and also needs webhooks with signature checks.
- **No login.** An unguessable id in an HttpOnly cookie identifies each person. Clearing cookies gives a new identity, so the seat limit needs real accounts to be effective.
- **Not included:** refunds, ticket delivery, and an admin screen for creating shows.
