<?php

namespace Tests\Unit\Quota;

use App\Services\Quota\DoveadmQuotaReader;
use App\Services\Quota\QuotaReadException;
use PHPUnit\Framework\TestCase;

class DoveadmQuotaReaderTest extends TestCase
{
    /** Real output captured from Dovecot 2.4.x with the quota plugin enabled. */
    private const LIMITED = '[{"root":"user","type":"STORAGE","value":"2048","limit":"1048576","percent":"0"},'
        .'{"root":"user","type":"MESSAGE","value":"12","limit":"5000","percent":"0"}]';

    private const UNLIMITED = '[{"root":"user","type":"STORAGE","value":"0","limit":"-","percent":"0"},'
        .'{"root":"user","type":"MESSAGE","value":"0","limit":"-","percent":"0"}]';

    private function reader(int $exit, string $out, string $err = '', ?array &$captured = null): DoveadmQuotaReader
    {
        return new DoveadmQuotaReader('/usr/bin/doveadm', 5.0, function (array $cmd, float $timeout) use ($exit, $out, $err, &$captured) {
            $captured = ['cmd' => $cmd, 'timeout' => $timeout];

            return [$exit, $out, $err];
        });
    }

    public function test_parses_limited_quota(): void
    {
        $usage = $this->reader(0, self::LIMITED)->usageFor('ana@local.test');

        $this->assertSame(2048 * 1024, $usage->usedBytes);
        $this->assertSame(1048576 * 1024, $usage->limitBytes);
        $this->assertSame(12, $usage->messages);
        $this->assertSame(5000, $usage->messageLimit);
        $this->assertSame(2, $usage->usedMb());
    }

    public function test_unlimited_quota_has_null_limits(): void
    {
        $usage = $this->reader(0, self::UNLIMITED)->usageFor('ana@local.test');

        $this->assertSame(0, $usage->usedBytes);
        $this->assertNull($usage->limitBytes);
        $this->assertNull($usage->messageLimit);
        $this->assertSame(0, $usage->usedMb());
    }

    public function test_used_mb_rounds_up(): void
    {
        $out = '[{"root":"user","type":"STORAGE","value":"1","limit":"-","percent":"0"}]';

        $usage = $this->reader(0, $out)->usageFor('a@b.c');

        $this->assertSame(1, $usage->usedMb());
        $this->assertSame(0, $usage->messages);
    }

    public function test_unknown_user_returns_null(): void
    {
        $this->assertNull($this->reader(67, '[]', "doveadm(x): Error: User doesn't exist")->usageFor('x@y.z'));
    }

    public function test_empty_result_returns_null(): void
    {
        $this->assertNull($this->reader(0, '[]')->usageFor('x@y.z'));
    }

    public function test_command_uses_argument_array_with_email_verbatim(): void
    {
        $captured = null;
        $this->reader(0, self::LIMITED, '', $captured)->usageFor('a b;rm -rf /@x.test');

        $this->assertSame(
            ['/usr/bin/doveadm', '-f', 'json', 'quota', 'get', '-u', 'a b;rm -rf /@x.test'],
            $captured['cmd'],
        );
        $this->assertSame(5.0, $captured['timeout']);
    }

    public function test_corrupt_json_throws(): void
    {
        $this->expectException(QuotaReadException::class);
        $this->reader(0, '[{"root":"user","type":"STOR')->usageFor('a@b.c');
    }

    public function test_non_json_output_throws(): void
    {
        $this->expectException(QuotaReadException::class);
        $this->reader(0, 'Fatal: something')->usageFor('a@b.c');
    }

    public function test_non_numeric_value_throws(): void
    {
        $this->expectException(QuotaReadException::class);
        $this->reader(0, '[{"root":"user","type":"STORAGE","value":"abc","limit":"-"}]')->usageFor('a@b.c');
    }

    public function test_malformed_row_throws(): void
    {
        $this->expectException(QuotaReadException::class);
        $this->reader(0, '["nope"]')->usageFor('a@b.c');
    }

    public function test_object_instead_of_list_throws(): void
    {
        $this->expectException(QuotaReadException::class);
        $this->reader(0, '{"type":"STORAGE"}')->usageFor('a@b.c');
    }

    public function test_nonzero_exit_throws_with_stderr(): void
    {
        $this->expectException(QuotaReadException::class);
        $this->expectExceptionMessage("Unknown command 'quota'");
        $this->reader(75, '', "Fatal: Unknown command 'quota', but plugin quota exists.")->usageFor('a@b.c');
    }

    public function test_missing_binary_throws_instead_of_fataling(): void
    {
        $reader = new DoveadmQuotaReader('/nonexistent/doveadm-xyz', 2.0);

        $this->expectException(QuotaReadException::class);
        $reader->usageFor('a@b.c');
    }
}
