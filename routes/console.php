<?php

use App\Booking\HoldService;
use App\Booking\PaymentService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('holds:expire', fn (HoldService $holds) => $this->info($holds->expireOld().' holds expired'))
    ->purpose('Mark old holds as expired (housekeeping)');
Artisan::command('payments:recover', fn (PaymentService $payments) => $this->info($payments->recover().' payments resolved'))
    ->purpose('Find out what happened to payments with no answer');

Schedule::command('holds:expire')->everyMinute()->withoutOverlapping(5);
Schedule::command('payments:recover')->everyTenSeconds()->withoutOverlapping(5);
