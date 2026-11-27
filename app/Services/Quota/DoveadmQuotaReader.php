<?php

namespace App\Services\Quota;

use Closure;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Reads quota through `doveadm -f json quota get -u <email>`.
 *
 * Verified output (Dovecot 2.4, quota plugin enabled); values are strings and
 * STORAGE is in KiB, "-" means no limit:
 *
 *   [{"root":"user","type":"STORAGE","value":"0","limit":"1048576","percent":"0"},
 *    {"root":"user","type":"MESSAGE","value":"0","limit":"5000","percent":"0"}]
 *
 * Unknown user (real userdb): exit code 67 (EX_NOUSER) and stdout "[]".
 * Plugin not loaded: exit code 75, "Unknown command 'quota'" on stderr.
 */
class DoveadmQuotaReader implements QuotaReader
{
    private const EX_NOUSER = 67;

    /** @var Closure(list<string>, float): array{0:int,1:string,2:string} */
    private Closure $runner;

    /**
     * @param  Closure(list<string>, float): array{0:int,1:string,2:string}|null  $runner  returns [exitCode, stdout, stderr]; injectable for tests
     */
    public function __construct(
        private readonly string $binary = 'doveadm',
        private readonly float $timeout = 10.0,
        ?Closure $runner = null,
    ) {
        $this->runner = $runner ?? self::runProcess(...);
    }

    public function usageFor(string $email): ?QuotaUsage
    {
        // Arguments go as an array: never interpreted by a shell.
        [$exit, $stdout, $stderr] = ($this->runner)(
            [$this->binary, '-f', 'json', 'quota', 'get', '-u', $email],
            $this->timeout,
        );

        if ($exit === self::EX_NOUSER) {
            return null;
        }

        if ($exit !== 0) {
            throw new QuotaReadException(sprintf(
                'doveadm exited with code %d: %s',
                $exit,
                trim($stderr) !== '' ? trim($stderr) : 'no error output',
            ));
        }

        return $this->parse($stdout);
    }

    private function parse(string $json): ?QuotaUsage
    {
        try {
            $rows = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new QuotaReadException('doveadm returned invalid JSON: '.$e->getMessage(), previous: $e);
        }

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new QuotaReadException('doveadm returned an unexpected JSON structure.');
        }

        if ($rows === []) {
            return null;
        }

        $storage = $messages = null;
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['type'])) {
                throw new QuotaReadException('doveadm returned a malformed quota row.');
            }
            // Several roots may exist; the first of each type is the user's own.
            match (strtoupper((string) $row['type'])) {
                'STORAGE' => $storage ??= $row,
                'MESSAGE' => $messages ??= $row,
                default => null,
            };
        }

        if ($storage === null) {
            return null;
        }

        $limitKib = $this->limit($storage['limit'] ?? null);

        return new QuotaUsage(
            usedBytes: $this->number($storage['value'] ?? null, 'STORAGE value') * 1024,
            limitBytes: $limitKib === null ? null : $limitKib * 1024,
            messages: $messages ? $this->number($messages['value'] ?? null, 'MESSAGE value') : 0,
            messageLimit: $messages ? $this->limit($messages['limit'] ?? null) : null,
        );
    }

    private function number(mixed $value, string $what): int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new QuotaReadException("doveadm returned a non-numeric {$what}.");
        }

        return (int) $value;
    }

    /** "-" or absent means unlimited; 0 is treated as unlimited too. */
    private function limit(mixed $value): ?int
    {
        if ($value === null || $value === '-' || $value === '') {
            return null;
        }

        $limit = $this->number($value, 'limit');

        return $limit === 0 ? null : $limit;
    }

    /** @return array{0:int,1:string,2:string} */
    private static function runProcess(array $command, float $timeout): array
    {
        $process = new Process($command, timeout: $timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new QuotaReadException("doveadm timed out after {$timeout}s.", previous: $e);
        } catch (\Throwable $e) {
            throw new QuotaReadException('Could not run doveadm: '.$e->getMessage(), previous: $e);
        }

        return [$process->getExitCode() ?? -1, $process->getOutput(), $process->getErrorOutput()];
    }
}
