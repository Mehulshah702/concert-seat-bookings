<?php

namespace App\Providers;

use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Swap this one line to use a real payment provider.
        $this->app->bind(PaymentGateway::class, FakeGateway::class);
    }
}
