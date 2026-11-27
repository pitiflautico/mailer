<?php

namespace Tests\Feature\Admin;

use App\Models\Domain;
use App\Models\Mailbox;
use App\Services\Quota\NullQuotaReader;
use App\Services\Quota\QuotaReader;
use App\Services\Quota\QuotaReadException;
use App\Services\Quota\QuotaUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncQuotasCommandTest extends TestCase
{
    use RefreshDatabase;

    private function mailbox(string $local, bool $active = true): Mailbox
    {
        $domain = Domain::firstOrCreate(['name' => 'local.test'], ['is_active' => true]);

        return Mailbox::withoutEvents(fn () => Mailbox::create([
            'domain_id' => $domain->id,
            'local_part' => $local,
            'email' => "{$local}@local.test",
            'password' => 'password123',
            'quota_mb' => 100,
            'used_mb' => 0,
            'is_active' => $active,
        ]));
    }

    private function fakeReader(array $map): void
    {
        $this->app->instance(QuotaReader::class, new class($map) implements QuotaReader
        {
            public function __construct(private array $map) {}

            public function usageFor(string $email): ?QuotaUsage
            {
                $v = $this->map[$email] ?? null;
                if ($v instanceof \Throwable) {
                    throw $v;
                }

                return $v;
            }
        });
    }

    public function test_updates_used_mb_and_skips_inactive_mailboxes(): void
    {
        $a = $this->mailbox('ana');
        $off = $this->mailbox('off', active: false);
        $this->fakeReader([
            'ana@local.test' => new QuotaUsage(5 * 1048576, 100 * 1048576, 3),
            'off@local.test' => new QuotaUsage(9 * 1048576, null, 1),
        ]);

        $this->artisan('mailcore:sync-quotas')->assertSuccessful();

        $this->assertSame(5, $a->fresh()->used_mb);
        $this->assertSame(0, $off->fresh()->used_mb);
    }

    public function test_one_failing_mailbox_does_not_abort_the_rest(): void
    {
        $bad = $this->mailbox('bad');
        $ok = $this->mailbox('ok');
        $this->fakeReader([
            'bad@local.test' => new QuotaReadException('boom'),
            'ok@local.test' => new QuotaUsage(7 * 1048576, null, 1),
        ]);

        $this->artisan('mailcore:sync-quotas')
            ->expectsOutputToContain('failed bad@local.test: boom')
            ->assertSuccessful();

        $this->assertSame(0, $bad->fresh()->used_mb);
        $this->assertSame(7, $ok->fresh()->used_mb);
    }

    public function test_unknown_mailbox_on_server_is_skipped_not_zeroed(): void
    {
        $m = $this->mailbox('ghost');
        $m->forceFill(['used_mb' => 42])->saveQuietly();
        $this->fakeReader([]);

        $this->artisan('mailcore:sync-quotas')->assertSuccessful();

        $this->assertSame(42, $m->fresh()->used_mb);
    }

    public function test_all_failures_returns_failure_exit_code(): void
    {
        $this->mailbox('bad');
        $this->fakeReader(['bad@local.test' => new QuotaReadException('boom')]);

        $this->artisan('mailcore:sync-quotas')->assertFailed();
    }

    public function test_can_sync_a_single_mailbox(): void
    {
        $a = $this->mailbox('ana');
        $b = $this->mailbox('bob');
        $this->fakeReader([
            'ana@local.test' => new QuotaUsage(3 * 1048576, null, 1),
            'bob@local.test' => new QuotaUsage(4 * 1048576, null, 1),
        ]);

        $this->artisan('mailcore:sync-quotas', ['email' => 'bob@local.test'])->assertSuccessful();

        $this->assertSame(0, $a->fresh()->used_mb);
        $this->assertSame(4, $b->fresh()->used_mb);
    }

    public function test_driver_config_selects_reader(): void
    {
        config(['mailcore.quota.driver' => 'null']);
        $this->assertInstanceOf(NullQuotaReader::class, app(QuotaReader::class));

        config(['mailcore.quota.driver' => 'doveadm']);
        $this->assertInstanceOf(\App\Services\Quota\DoveadmQuotaReader::class, app(QuotaReader::class));
    }
}
