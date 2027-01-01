<?php

namespace App\Modules\Subscriptions;

use App\Modules\Subscriptions\Console\SendExpiryReminders;
use App\Modules\Subscriptions\Http\Middleware\EnsureSubscriptionManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class SubscriptionsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (!config('subscriptions.enabled')) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__ . '/database/migrations');
        $this->loadViewsFrom(__DIR__ . '/views', 'subscriptions');

        if (!$this->app->routesAreCached()) {
            Route::middleware(['api', 'auth:api', EnsureSubscriptionManager::class])
                ->prefix('api/admin/subscriptions')
                ->group(__DIR__ . '/routes.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([SendExpiryReminders::class]);
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('subscriptions:send-reminders')
                    ->dailyAt('09:00')
                    ->timezone(config('subscriptions.timezone'));
            });
        }
    }
}
