<?php

namespace App\Providers;

use App\Services\Otp\OtpDeliveryProvider;
use App\Services\Otp\UnconfiguredOtpDeliveryProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(OtpDeliveryProvider::class, UnconfiguredOtpDeliveryProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
