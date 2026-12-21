<?php

namespace App\Providers;

use App\Services\QuestionBank;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One per request: it remembers the questions it has already looked up.
        $this->app->scoped(QuestionBank::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
