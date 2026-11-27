<?php

namespace App\Providers;

use App\Models\Mailbox;
use App\Observers\MailboxObserver;
use App\Services\Quota\DoveadmQuotaReader;
use App\Services\Quota\NullQuotaReader;
use App\Services\Quota\QuotaReader;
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

        $this->app->bind(QuotaReader::class, fn () => match (config('mailcore.quota.driver')) {
            'doveadm' => new DoveadmQuotaReader(
                (string) config('mailcore.quota.doveadm_binary', 'doveadm'),
                (float) config('mailcore.quota.timeout', 10),
            ),
            default => new NullQuotaReader,
        });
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
