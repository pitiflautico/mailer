<?php

namespace App\Providers;

use App\Models\Mailbox;
use App\Observers\MailboxObserver;
use App\Webmail\Security\HostGuard;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(HostGuard::class, fn () => HostGuard::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(function ($user, $ability) {
            return $user->hasRole('super_admin') ? true : null;
        });

        // Register Mailbox Observer to auto-create mail directories
        Mailbox::observe(MailboxObserver::class);
    }
}
