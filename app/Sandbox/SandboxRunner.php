<?php

namespace App\Sandbox;

use App\Enums\CodeLanguage;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Runs untrusted code in a throwaway container: no network, read-only root filesystem,
 * non-root user, no capabilities, and CPU, memory, process, output and time limits.
 * One call = one container. Threat model: docs/sandbox-security.md.
 */
class SandboxRunner
{
    /** "nobody" in the Alpine images. */
    private const USER = '65534:65534';

    /**
     * `docker run` exits with 125 when Docker itself fails, 126 when the image's command cannot
     * be run, 127 when it is not found; the shell also returns 127 when the docker binary is
     * missing. run.sh maps a program's own 125-127 to 1, so these always mean the sandbox broke.
     */
    private const DOCKER_ERRORS = [125, 126, 127];

    /** 128 + SIGKILL: run.sh's timeout, or the OOM killer. */
    private const KILLED = 137;

    public function run(CodeLanguage $language, string $code, ?string $stdin, int $timeLimitMs, int $memoryMb): RunResult
    {
        if (strlen($code) > (int) config('sandbox.max_code_bytes')) {
            throw new InvalidArgumentException('The code is too long for the sandbox.');
        }

        $name = 'sbx-'.Str::uuid();
        $limit = (int) config('sandbox.output_limit_bytes');
        $deadlineMs = $timeLimitMs + (int) config('sandbox.startup_grace_ms');

        $started = hrtime(true);

        // Our own deadline below kills the container first; this only catches a stuck CLI.
        $process = Process::input($stdin ?? '')
            ->timeout(intdiv($deadlineMs, 1000) + 30)
            ->start($this->command($name, $language, $code, $memoryMb, $timeLimitMs));

        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $truncated = false;

        // Read as we go: buffering everything first would let `while True: print()` fill the worker's memory.
        while ($process->running()) {
            $stdout .= $process->latestOutput();
            $stderr .= $process->latestErrorOutput();

            if (strlen($stdout) > $limit || strlen($stderr) > $limit) {
                $truncated = true;
                break;
            }

            if (self::elapsedMs($started) > $deadlineMs) {
                $timedOut = true;
                break;
            }

            usleep(10_000);
        }

        // Killing the CLI would leave the container running: kill the container itself.
        if ($timedOut || $truncated) {
            $this->kill($name);
        }

        $result = $process->wait();
        $stdout .= $process->latestOutput();
        $stderr .= $process->latestErrorOutput();

        $durationMs = self::elapsedMs($started);

        // run.sh kills the program at the limit (SIGKILL, so 137). An out-of-memory kill is
        // also 137 but usually comes earlier; either way the test fails, only the label differs.
        if ($result->exitCode() === self::KILLED && $durationMs >= $timeLimitMs) {
            $timedOut = true;
        }

        if (in_array($result->exitCode(), self::DOCKER_ERRORS, true) && ! $timedOut && ! $truncated) {
            throw new SandboxException('The sandbox could not run the code: '.trim($stderr));
        }

        return new RunResult(
            stdout: self::clean($stdout, $limit),
            stderr: self::clean($stderr, $limit),
            exitCode: $result->exitCode(),
            durationMs: $durationMs,
            timedOut: $timedOut,
            outputTruncated: $truncated,
        );
    }

    /**
     * @return list<string>
     */
    private function command(string $name, CodeLanguage $language, string $code, int $memoryMb, int $timeLimitMs): array
    {
        $tmpfsMb = (int) config('sandbox.tmpfs_size_mb');

        $command = [
            config('sandbox.docker_binary'), 'run',
            '--rm', '--interactive', '--pull', 'never',
            '--name', $name, '--label', 'elearning.sandbox=1', '--hostname', 'sandbox',
            '--network', 'none',
            '--user', self::USER,
            '--read-only', '--tmpfs', "/tmp:rw,noexec,nosuid,nodev,size={$tmpfsMb}m,mode=1777",
            '--cpus', (string) config('sandbox.cpus'),
            // Same value for swap: no swap at all.
            '--memory', "{$memoryMb}m", '--memory-swap', "{$memoryMb}m",
            '--pids-limit', (string) config('sandbox.pids_limit'),
            '--ulimit', 'nofile=64:64',
            '--ulimit', 'fsize='.($tmpfsMb * 1024 * 1024),
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--init',
        ];

        // The CLI reads the profile file itself and sends it to the daemon.
        if ($profile = config('sandbox.seccomp_profile')) {
            array_push($command, '--security-opt', "seccomp={$profile}");
        }

        if ($runtime = config('sandbox.runtime')) {
            array_push($command, '--runtime', $runtime);
        }

        array_push($command,
            '--env', 'SANDBOX_CODE='.base64_encode($code),
            '--env', 'SANDBOX_TIMEOUT='.sprintf('%.3F', $timeLimitMs / 1000),
            config("sandbox.images.{$language->value}"),
        );

        return $command;
    }

    private function kill(string $name): void
    {
        // Fails harmlessly if the container already stopped; --rm then removes it.
        Process::timeout(10)->run([config('sandbox.docker_binary'), 'kill', $name]);
    }

    /**
     * PostgreSQL text columns refuse NUL bytes and invalid UTF-8, which a program can print.
     */
    private static function clean(string $output, int $limit): string
    {
        return mb_scrub(str_replace("\0", '', substr($output, 0, $limit)), 'UTF-8');
    }

    private static function elapsedMs(int|float $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
