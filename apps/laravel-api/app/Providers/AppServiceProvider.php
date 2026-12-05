<?php

namespace App\Providers;

use App\Support\EnvLoader;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        EnvLoader::ensureAppKey();
        EnvLoader::configureSharedHostingDefaults();
        EnvLoader::configureDatabase();
    }
}
