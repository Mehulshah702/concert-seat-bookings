<?php

namespace Tests\Feature;

use App\Booking\BookingException;
use App\Booking\HoldService;
use App\Booking\PaymentService;
use App\Payments\ChargeResult;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use DatabaseMigrations; // real commits, unlike RefreshDatabase's wrapping transaction

    private string $ana;
    private string $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        [$this->ana, $this->ben] = [(string) Str::uuid(), (string) Str::uuid()];
    }

    private function holds(): HoldService { return app(HoldService::class); }

    private function pay(string $user, string $holdId, string $token = 'tok_ok', string $key = 'k1'): array
    {
        return app(PaymentService::class)->pay($user, $holdId, $key, $token);
    }

    private function passDeadline(string $holdId): void
    {
        DB::update("UPDATE holds SET expires_at = NOW(6) - INTERVAL 1 SECOND WHERE id = ?", [$holdId]);
    }

    private function assertRefused(string $error, callable $work): void
    {
        try {
            $work();
        } catch (BookingException $e) {
            $this->assertSame($error, $e->error);

            return;
        }
        $this->fail("Expected $error");
    }

    private function moneyTaken(): int
    {
        return (int) DB::scalar("SELECT coalesce(sum(amount), 0) FROM fake_provider_charges WHERE status = 'SUCCEEDED'");
    }

    public function test_hold_pay_and_book(): void
    {
        $hold = $this->holds()->hold($this->ana, 1, [1, 2]);
        $this->assertSame(1_500_000, $hold['amount']);
        $this->assertStringStartsWith('HHF', $this->holds()->availability(1));

        [$status, $booked] = $this->pay($this->ana, $hold['id']);
        $this->assertSame(['SUCCEEDED', 'CONFIRMED'], [$status, $booked['status']]);
        $this->assertStringStartsWith('SSF', $this->holds()->availability(1));
        $this->assertSame(1_500_000, $this->moneyTaken());
    }

    public function test_hold_is_all_or_nothing(): void
    {
        $this->holds()->hold($this->ana, 1, [2]);
        $this->assertRefused('SEATS_TAKEN', fn () => $this->holds()->hold($this->ben, 1, [1, 2, 3]));
        $this->assertStringStartsWith('FHF', $this->holds()->availability(1));
        $this->assertNull($this->holds()->mine($this->ben, 1)['hold']);
    }

    public function test_expired_hold_frees_seats_without_any_background_job(): void
    {
        $old = $this->holds()->hold($this->ana, 1, [1, 2]);
        $this->passDeadline($old['id']);
        $this->assertStringStartsWith('FF', $this->holds()->availability(1));

        $new = $this->holds()->hold($this->ben, 1, [1]);
        $this->assertSame('ACTIVE', $new['status']);
        $this->assertRefused('HOLD_EXPIRED', fn () => $this->pay($this->ana, $old['id']));
        $this->assertSame(0, $this->moneyTaken());
        $this->assertStringStartsWith('HF', $this->holds()->availability(1));
    }

    public function test_person_can_hold_again_after_own_hold_expired(): void
    {
        $old = $this->holds()->hold($this->ana, 1, [1]);
        $this->passDeadline($old['id']);
        $this->assertSame([5], $this->holds()->hold($this->ana, 1, [5])['seatIds']);
    }

    public function test_retry_returns_same_hold_but_second_hold_is_refused(): void
    {
        $a = $this->holds()->hold($this->ana, 1, [1, 2]);
        $this->assertSame($a['id'], $this->holds()->hold($this->ana, 1, [2, 1])['id']);
        $this->assertRefused('ALREADY_HOLDING', fn () => $this->holds()->hold($this->ana, 1, [3]));
    }

    public function test_seat_limit_counts_earlier_bookings(): void
    {
        $this->assertRefused('TOO_MANY_SEATS', fn () => $this->holds()->hold($this->ana, 1, range(1, 7)));
        $this->pay($this->ana, $this->holds()->hold($this->ana, 1, range(1, 5))['id']);
        $this->assertRefused('TOO_MANY_SEATS', fn () => $this->holds()->hold($this->ana, 1, [10, 11]));
        $this->assertSame('ACTIVE', $this->holds()->hold($this->ana, 1, [10])['status']);
    }

    public function test_same_key_charges_once(): void
    {
        $hold = $this->holds()->hold($this->ana, 1, [1]);
        $this->pay($this->ana, $hold['id']);
        $this->assertSame('SUCCEEDED', $this->pay($this->ana, $hold['id'])[0]);
        $this->assertRefused('ALREADY_BOOKED', fn () => $this->pay($this->ana, $hold['id'], 'tok_ok', 'k2'));
        $this->assertSame(750_000, $this->moneyTaken());
    }

    public function test_declined_card_can_retry_but_deadline_does_not_move(): void
    {
        $hold = $this->holds()->hold($this->ana, 1, [1]);
        $deadline = DB::scalar('SELECT expires_at FROM holds WHERE id = ?', [$hold['id']]);
        [$status, $after] = $this->pay($this->ana, $hold['id'], 'tok_decline');
        $this->assertSame(['DECLINED', 'ACTIVE'], [$status, $after['status']]);
        $this->assertSame($deadline, DB::scalar('SELECT expires_at FROM holds WHERE id = ?', [$hold['id']]));
        $this->assertSame('SUCCEEDED', $this->pay($this->ana, $hold['id'], 'tok_ok', 'k2')[0]);
    }

    public function test_lost_reply_keeps_seats_past_the_deadline_then_recovers(): void
    {
        config(['booking.recover_after_seconds' => 0]);
        $hold = $this->holds()->hold($this->ana, 1, [1]);
        $this->assertSame('PENDING', $this->pay($this->ana, $hold['id'], 'tok_timeout')[0]);
        $this->passDeadline($hold['id']);
        $this->holds()->expireOld();
        $this->assertRefused('SEATS_TAKEN', fn () => $this->holds()->hold($this->ben, 1, [1]));

        $this->assertSame(1, app(PaymentService::class)->recover());
        $this->assertSame('CONFIRMED', $this->holds()->get($this->ana, $hold['id'])['status']);
        $this->assertSame(750_000, $this->moneyTaken());
    }

    public function test_crash_before_charging_takes_no_money_even_if_the_charge_arrives_late(): void
    {
        config(['booking.recover_after_seconds' => 0]);
        $lost = new class extends FakeGateway
        {
            public ?string $key = null;

            public function charge(string $key, int $amount, string $token): ChargeResult
            {
                $this->key = $key;
                throw new \RuntimeException('request never arrived');
            }
        };
        $this->app->instance(PaymentGateway::class, $lost);
        $hold = $this->holds()->hold($this->ana, 1, [1]);
        $this->pay($this->ana, $hold['id']);
        app(PaymentService::class)->recover();
        $this->assertSame('ACTIVE', $this->holds()->get($this->ana, $hold['id'])['status']);

        $this->assertSame('CANCELLED', (new FakeGateway)->charge($lost->key, 750_000, 'tok_ok')->status);
        $this->assertSame(0, $this->moneyTaken());
    }

    public function test_cannot_release_while_paying_but_can_before(): void
    {
        $hold = $this->holds()->hold($this->ana, 1, [1]);
        $this->pay($this->ana, $hold['id'], 'tok_timeout');
        $this->assertRefused('PAYMENT_IN_PROGRESS', fn () => $this->holds()->release($this->ana, $hold['id']));

        $other = $this->holds()->hold($this->ben, 1, [2]);
        $this->assertSame('RELEASED', $this->holds()->release($this->ben, $other['id'])['status']);
        $this->assertStringStartsWith('HF', $this->holds()->availability(1));
    }

    public function test_other_people_cannot_touch_my_hold(): void
    {
        $id = $this->holds()->hold($this->ana, 1, [1])['id'];
        $this->assertRefused('HOLD_NOT_FOUND', fn () => $this->holds()->get($this->ben, $id));
        $this->assertRefused('HOLD_NOT_FOUND', fn () => $this->holds()->release($this->ben, $id));
        $this->assertRefused('HOLD_NOT_FOUND', fn () => $this->pay($this->ben, $id));
    }

    public function test_database_itself_refuses_a_double_sale(): void
    {
        $this->pay($this->ana, $this->holds()->hold($this->ana, 1, [1])['id']);
        $other = $this->holds()->hold($this->ben, 1, [2]);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::insert('INSERT INTO booking_seats (seat_id, hold_id) VALUES (1, ?)', [$other['id']]);
    }

    public function test_nobody_can_hold_before_the_sale_opens_or_after_the_show_starts(): void
    {
        DB::update("UPDATE shows SET on_sale_at = NOW(6) + INTERVAL 1 HOUR");
        $this->assertRefused('NOT_ON_SALE', fn () => $this->holds()->hold($this->ana, 1, [1]));
        DB::update("UPDATE shows SET on_sale_at = NOW(6) - INTERVAL 2 HOUR, starts_at = NOW(6) - INTERVAL 1 HOUR");
        $this->assertRefused('SALE_CLOSED', fn () => $this->holds()->hold($this->ana, 1, [1]));
    }

    public function test_background_commands_expire_holds_and_recover_payments(): void
    {
        config(['booking.recover_after_seconds' => 0]);
        $old = $this->holds()->hold($this->ana, 1, [1]);
        $this->passDeadline($old['id']);
        $paid = $this->holds()->hold($this->ben, 1, [2]);
        $this->pay($this->ben, $paid['id'], 'tok_timeout');

        $this->artisan('holds:expire')->expectsOutput('1 holds expired')->assertSuccessful();
        $this->artisan('payments:recover')->expectsOutput('1 payments resolved')->assertSuccessful();
        $this->assertSame('EXPIRED', DB::scalar('SELECT status FROM holds WHERE id = ?', [$old['id']]));
        $this->assertSame('CONFIRMED', DB::scalar('SELECT status FROM holds WHERE id = ?', [$paid['id']]));
    }

    /** Same lock order as hold(): by the time settle() locks the hold, it must already own the seats. */
    public function test_payment_locks_seats_before_the_hold(): void
    {
        config(['database.connections.rival' => config('database.connections.mysql')]);
        $hold = $this->holds()->hold($this->ana, 1, [1]);
        $seatWasLocked = null;
        DB::listen(function ($query) use (&$seatWasLocked) {
            if ($query->connectionName !== 'rival' && str_starts_with($query->sql, 'SELECT 1 FROM holds')) {
                try {
                    DB::connection('rival')->select('SELECT 1 FROM seats WHERE id = 1 FOR UPDATE NOWAIT');
                    $seatWasLocked = false;
                } catch (QueryException) {
                    $seatWasLocked = true;
                }
            }
        });
        $this->pay($this->ana, $hold['id']);
        DB::purge('rival');
        $this->assertTrue($seatWasLocked);
    }

    /** MySQL's default would keep showing the old value, and a seat taken while we waited would look free. */
    public function test_a_transaction_sees_what_others_have_just_saved(): void
    {
        config(['database.connections.rival' => config('database.connections.mysql')]);
        DB::transaction(function () {
            $this->assertSame(750_000, DB::scalar('SELECT price FROM seats WHERE id = 1'));
            DB::connection('rival')->update('UPDATE seats SET price = 1 WHERE id = 1');
            $this->assertSame(1, DB::scalar('SELECT price FROM seats WHERE id = 1'));
        });
        DB::purge('rival');
    }

    public function test_http_api(): void
    {
        $this->getJson('/api/shows/1')->assertOk()->assertJsonCount(440, 'seats');
        $this->getJson('/api/shows/99')->assertNotFound();
        $this->postJson('/api/shows/1/holds', ['seatIds' => ['x']])->assertUnprocessable();
        $this->postJson('/api/shows/1/holds', ['seatIds' => [1, 1]])->assertUnprocessable();
        $this->postJson('/api/shows/1/holds', ['seatIds' => [9999]])->assertNotFound();

        $this->withCredentials()->withUnencryptedCookie('sid', $this->ana);
        $id = $this->postJson('/api/shows/1/holds', ['seatIds' => [1]])->assertCreated()->json('id');
        $this->postJson("/api/holds/$id/pay", ['token' => 'tok_ok'])->assertUnprocessable(); // no key
        $key = ['Idempotency-Key' => 'a'];
        $this->postJson("/api/holds/$id/pay", ['token' => 'tok_decline'], $key)->assertStatus(402)->assertJsonPath('hold.status', 'ACTIVE');
        $this->postJson("/api/holds/$id/pay", ['token' => 'tok_ok'], ['Idempotency-Key' => 'b'])->assertOk()->assertJsonPath('status', 'CONFIRMED');
        $this->getJson('/api/shows/1/mine')->assertOk()->assertJsonCount(1, 'bookings');
        $this->get('/')->assertOk()->assertSee('app.js');
    }
}
