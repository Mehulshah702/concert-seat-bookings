<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Raw SQL on purpose: checks, unique indexes and views are where the guarantees live.
// One statement per call: in a multi-statement string MySQL hides errors after the first.
// Times are DATETIME(6) in UTC; config/database.php sets every connection to UTC.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
        CREATE TABLE shows (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            name       VARCHAR(200) NOT NULL,
            venue      VARCHAR(200) NOT NULL,
            starts_at  DATETIME(6) NOT NULL,
            on_sale_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB
        SQL);

        // One person's attempt to buy some seats. A CONFIRMED hold is the booking.
        //   ACTIVE -> PAYING -> CONFIRMED
        //   ACTIVE -> EXPIRED | RELEASED,  PAYING -> ACTIVE (declined)
        // is_open is NULL for finished holds, and a unique index ignores NULLs. So a person
        // can have many finished holds but only one open hold per show.
        DB::statement(<<<'SQL'
        CREATE TABLE holds (
            id         CHAR(36) CHARACTER SET ascii PRIMARY KEY,
            show_id    INT NOT NULL,
            user_id    CHAR(36) CHARACTER SET ascii NOT NULL,
            status     VARCHAR(10) NOT NULL CHECK (status IN ('ACTIVE','PAYING','CONFIRMED','EXPIRED','RELEASED')),
            amount     INT NOT NULL CHECK (amount >= 0),   -- paise, fixed when the hold is made
            expires_at DATETIME(6) NOT NULL,
            created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            is_open    TINYINT AS (CASE WHEN status IN ('ACTIVE','PAYING') THEN 1 END) STORED,
            UNIQUE KEY one_open_hold_per_person (user_id, show_id, is_open),
            KEY holds_to_expire (status, expires_at),
            FOREIGN KEY (show_id) REFERENCES shows(id)
        ) ENGINE=InnoDB
        SQL);

        // A seat only points at its latest hold. Free/held/sold is worked out from that
        // hold, so there is no second status column that could disagree with it.
        DB::statement(<<<'SQL'
        CREATE TABLE seats (
            id      INT AUTO_INCREMENT PRIMARY KEY,
            show_id INT NOT NULL,
            section VARCHAR(50) NOT NULL,
            `row`   VARCHAR(5) NOT NULL,
            number  INT NOT NULL,
            price   INT NOT NULL CHECK (price >= 0),
            hold_id CHAR(36) CHARACTER SET ascii NULL,
            UNIQUE KEY one_seat_per_place (show_id, `row`, number),
            FOREIGN KEY (show_id) REFERENCES shows(id),
            FOREIGN KEY (hold_id) REFERENCES holds(id)
        ) ENGINE=InnoDB
        SQL);

        DB::statement(<<<'SQL'
        CREATE TABLE hold_seats (
            hold_id CHAR(36) CHARACTER SET ascii NOT NULL,
            seat_id INT NOT NULL,
            PRIMARY KEY (hold_id, seat_id),
            FOREIGN KEY (hold_id) REFERENCES holds(id),
            FOREIGN KEY (seat_id) REFERENCES seats(id)
        ) ENGINE=InnoDB
        SQL);

        // The final guard: seat_id is the primary key, so a seat cannot be sold twice
        // even if the application code has a bug.
        DB::statement(<<<'SQL'
        CREATE TABLE booking_seats (
            seat_id INT PRIMARY KEY,
            hold_id CHAR(36) CHARACTER SET ascii NOT NULL,
            FOREIGN KEY (seat_id) REFERENCES seats(id),
            FOREIGN KEY (hold_id) REFERENCES holds(id)
        ) ENGINE=InnoDB
        SQL);

        // id is also the idempotency key sent to the provider; idempotency_key is the browser's.
        // is_good works like holds.is_open: one pending or successful payment per hold.
        DB::statement(<<<'SQL'
        CREATE TABLE payments (
            id              CHAR(36) CHARACTER SET ascii PRIMARY KEY,
            hold_id         CHAR(36) CHARACTER SET ascii NOT NULL,
            idempotency_key VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            amount          INT NOT NULL,
            status          VARCHAR(10) NOT NULL CHECK (status IN ('PENDING','SUCCEEDED','DECLINED','CANCELLED')),
            provider_ref    VARCHAR(100) NULL UNIQUE,
            created_at      DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            is_good         TINYINT AS (CASE WHEN status IN ('PENDING','SUCCEEDED') THEN 1 END) STORED,
            UNIQUE KEY one_payment_per_key (hold_id, idempotency_key),
            UNIQUE KEY one_good_payment_per_hold (hold_id, is_good),
            KEY payments_to_recover (status, created_at),
            FOREIGN KEY (hold_id) REFERENCES holds(id)
        ) ENGINE=InnoDB
        SQL);

        // OR REPLACE: migrate:fresh drops tables but leaves views behind.
        // The one definition of "this hold still owns its seats" (is_live).
        DB::statement(<<<'SQL'
        CREATE OR REPLACE VIEW hold_states AS
        SELECT h.*, (h.status IN ('PAYING','CONFIRMED') OR (h.status = 'ACTIVE' AND h.expires_at > NOW(6))) AS is_live
        FROM holds h
        SQL);

        DB::statement(<<<'SQL'
        CREATE OR REPLACE VIEW seat_states AS
        SELECT s.id, s.show_id,
               CASE WHEN h.id IS NULL OR NOT h.is_live THEN 'F'
                    WHEN h.status = 'CONFIRMED' THEN 'S'
                    ELSE 'H' END AS state
        FROM seats s LEFT JOIN hold_states h ON h.id = s.hold_id
        SQL);

        // Belongs to the fake payment provider. The booking code never reads it.
        DB::statement(<<<'SQL'
        CREATE TABLE fake_provider_charges (
            charge_key VARCHAR(100) PRIMARY KEY,
            amount     INT NOT NULL,
            status     VARCHAR(10) NOT NULL,
            ref        VARCHAR(100) NOT NULL
        ) ENGINE=InnoDB
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS seat_states, hold_states');
        DB::statement('DROP TABLE IF EXISTS fake_provider_charges, payments, booking_seats, hold_seats, seats, holds, shows');
    }
};
