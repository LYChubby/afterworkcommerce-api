<?php

namespace App\Providers;

use App\Contracts\SnapGateway;
use App\Services\MidtransSnapGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            SnapGateway::class,
            MidtransSnapGateway::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
