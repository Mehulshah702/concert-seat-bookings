<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    /** One show with 440 seats in 22 rows. Does nothing if a show exists. */
    public function run(): void
    {
        DB::transaction(function () {
            if (DB::table('shows')->exists()) {
                return;
            }
            DB::insert("INSERT INTO shows (name, venue, starts_at, on_sale_at)
                VALUES ('Monsoon Lights Tour', 'Riverside Arena', NOW(6) + INTERVAL 30 DAY, NOW(6))");
            $showId = (int) DB::getPdo()->lastInsertId();
            $row = 'A';
            foreach ([['Front', 4, 750_000], ['Middle', 8, 400_000], ['Back', 10, 180_000]] as [$section, $rows, $price]) {
                for ($r = 0; $r < $rows; $r++, $row++) {
                    DB::table('seats')->insert(array_map(fn ($n) => ['show_id' => $showId, 'section' => $section,
                        'row' => $row, 'number' => $n, 'price' => $price], range(1, 20)));
                }
            }
        });
    }
}
