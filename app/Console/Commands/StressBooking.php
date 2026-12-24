<?php

namespace App\Console\Commands;

use App\Booking\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/** Real HTTP requests against several server processes, then an audit of the books. Uses its own database. */
class StressBooking extends Command
{
    protected $signature = 'booking:stress {--servers=8} {--same-seat=200} {--rounds=6} {--people=60}';

    protected $description = 'Prove that simultaneous buyers never double-book or pay for nothing';

    private const DATABASE = 'concert_stress';

    private const FIRST_PORT = 8101;

    private array $tally = [];

    public function handle(): int
    {
        config(['database.connections.mysql.database' => self::DATABASE, 'booking.recover_after_seconds' => 0]);
        DB::purge();
        Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);

        $servers = $this->startServers();
        try {
            return $this->attack();
        } finally {
            foreach ($servers as $s) {
                $s->stop(0);
            }
        }
    }

    private function attack(): int
    {
        // 1. Everyone wants seat 1 at the same moment.
        $start = microtime(true);
        $n = (int) $this->option('same-seat');
        $people = array_map(fn () => (string) Str::uuid(), range(1, $n));
        $this->send(array_map(fn ($id) => [$id, '/api/shows/1/holds', ['seatIds' => [1]], []], $people), 'same seat');
        $this->info(sprintf('%d people wanted seat 1: %d got it (%.1fs)', $n, $this->tally['same seat 201'] ?? 0, microtime(true) - $start));

        // 2. Rounds of overlapping picks among 40 seats, in random order, to provoke deadlocks.
        //    Winners double click Pay; some cards fail, some replies get lost, some people walk away.
        for ($round = 0; $round < (int) $this->option('rounds'); $round++) {
            $jobs = [];
            for ($i = 0; $i < (int) $this->option('people'); $i++) {
                $seats = (array) array_rand(array_flip(range(2, 41)), random_int(2, 4));
                shuffle($seats);
                $jobs[] = [(string) Str::uuid(), '/api/shows/1/holds', ['seatIds' => $seats], []];
            }
            $payments = [];
            foreach ($this->send($jobs, 'hold') as $i => $response) {
                $roll = random_int(1, 10);
                if (! $response instanceof Response || $response->status() !== 201 || $roll <= 3) {
                    continue;
                }
                $token = match ($roll) { 4 => 'tok_decline', 5, 6 => 'tok_timeout', default => 'tok_ok' };
                $pay = [$jobs[$i][0], "/api/holds/{$response->json('id')}/pay", ['token' => $token], ['Idempotency-Key' => (string) Str::uuid()]];
                array_push($payments, $pay, $pay);
            }
            $this->send($payments, 'pay');
            // Unpaid holds run out, so the next round fights over them again.
            DB::update("UPDATE holds SET expires_at = NOW(6) WHERE status = 'ACTIVE'");
        }
        $recovered = app(PaymentService::class)->recover();

        ksort($this->tally);
        $this->table(['request and status', 'count'], collect($this->tally)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->line("payments with lost replies recovered: $recovered; seats sold: ".DB::scalar('SELECT count(*) FROM booking_seats'));

        $checks = [
            'winners of seat 1 (must be 1)' => abs(1 - ($this->tally['same seat 201'] ?? 0)),
            'server errors or lost connections' => collect($this->tally)->filter(fn ($v, $k) => preg_match('/(500|failed)$/', $k))->sum(),
            'seats in two confirmed holds' => DB::scalar("SELECT count(*) FROM (SELECT seat_id FROM hold_seats JOIN holds h ON h.id = hold_id WHERE h.status = 'CONFIRMED' GROUP BY seat_id HAVING count(*) > 1) x"),
            'charges without a booking' => DB::scalar("SELECT count(*) FROM fake_provider_charges c WHERE c.status = 'SUCCEEDED' AND NOT EXISTS (
                SELECT 1 FROM payments p JOIN holds h ON h.id = p.hold_id WHERE p.provider_ref = c.ref AND h.status = 'CONFIRMED' AND h.amount = c.amount)"),
            'bookings without exactly one charge' => DB::scalar("SELECT count(*) FROM holds h WHERE h.status = 'CONFIRMED' AND 1 <> (
                SELECT count(*) FROM payments p JOIN fake_provider_charges c ON c.ref = p.provider_ref AND c.status = 'SUCCEEDED' WHERE p.hold_id = h.id)"),
            'booked seats now pointing at someone else' => DB::scalar('SELECT count(*) FROM booking_seats b JOIN seats s ON s.id = b.seat_id WHERE NOT (s.hold_id <=> b.hold_id)'),
            'payments left unresolved' => DB::scalar("SELECT count(*) FROM payments WHERE status = 'PENDING'"),
        ];
        $this->table(['audit', 'problems'], collect($checks)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $ok = array_sum($checks) === 0;
        $ok ? $this->info('PASS') : $this->error('FAIL');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** @param array $jobs list of [user id, path, body, headers], spread over all servers */
    private function send(array $jobs, string $name): array
    {
        if (! $jobs) {
            return [];
        }
        $responses = Http::pool(fn (Pool $pool) => array_map(fn ($i, $job) => $pool->as((string) $i)
            ->withHeaders(['Cookie' => "sid={$job[0]}", 'Accept' => 'application/json', ...$job[3]])->timeout(60)->connectTimeout(30)
            ->post($this->url($i).$job[1], $job[2]), array_keys($jobs), $jobs));
        foreach ($responses as $r) {
            $key = $name.' '.($r instanceof Response ? $r->status() : 'failed');
            $this->tally[$key] = ($this->tally[$key] ?? 0) + 1;
        }

        return $responses;
    }

    private function url(int $i): string
    {
        return 'http://127.0.0.1:'.(self::FIRST_PORT + $i % (int) $this->option('servers'));
    }

    /** @return Process[] */
    private function startServers(): array
    {
        $servers = [];
        for ($i = 0; $i < (int) $this->option('servers'); $i++) {
            $servers[] = $p = new Process([PHP_BINARY, '-S', substr($this->url($i), 7), '-t', public_path(), base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
                public_path(), ['DB_DATABASE' => self::DATABASE, 'FAKE_PROVIDER_LATENCY_MS' => '50'], null, null);
            $p->disableOutput();
            $p->start();
        }
        foreach ($servers as $i => $p) {
            retry(50, fn () => Http::timeout(5)->get($this->url($i).'/up')->throw(), 200);
        }

        return $servers;
    }
}
