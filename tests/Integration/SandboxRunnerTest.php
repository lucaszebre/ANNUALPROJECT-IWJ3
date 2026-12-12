<?php

use App\Enums\CodeLanguage;
use App\Sandbox\RunResult;
use App\Sandbox\SandboxRunner;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

/**
 * Runs an empty program: says why the sandbox cannot run here, or null when it can.
 * `docker image inspect` would not do: docker-proxy only allows the container endpoints.
 */
function sandboxUnavailable(string $image): ?string
{
    $probe = Process::timeout(60)->run([
        config('sandbox.docker_binary'), 'run', '--rm', '--pull', 'never', '--network', 'none',
        '--env', 'SANDBOX_CODE=', '--env', 'SANDBOX_TIMEOUT=5', $image,
    ]);

    return $probe->successful() ? null : "Cannot run {$image}: ".trim($probe->errorOutput());
}

beforeEach(function () {
    if ($reason = sandboxUnavailable(config('sandbox.images.python'))) {
        $this->markTestSkipped($reason);
    }
});

function runPython(string $code, ?string $stdin = null, int $timeLimitMs = 2000, int $memoryMb = 64): RunResult
{
    return app(SandboxRunner::class)->run(CodeLanguage::Python, $code, $stdin, $timeLimitMs, $memoryMb);
}

function leftoverSandboxes(): string
{
    return trim(Process::run([config('sandbox.docker_binary'), 'ps', '-aq', '--filter', 'label=elearning.sandbox=1'])->output());
}

it('runs a program with the test input', function () {
    $run = runPython('print(int(input()) * 2)', "21\n");

    expect($run->succeeded())->toBeTrue()
        ->and($run->stdout)->toBe("42\n");
});

it('runs as an unprivileged user', function () {
    expect(runPython('import os; print(os.getuid())')->stdout)->toBe("65534\n");
});

it('kills an infinite loop', function () {
    $run = runPython('while True: pass', timeLimitMs: 1000);

    expect($run->timedOut)->toBeTrue()
        ->and($run->durationMs)->toBeLessThan(1000 + config('sandbox.startup_grace_ms') + 2000)
        ->and(leftoverSandboxes())->toBe('');
});

it('contains a fork bomb', function () {
    $run = runPython(<<<'PY'
        import os, time
        forked = 0
        try:
            while True:
                if os.fork() == 0:
                    time.sleep(30)
                    os._exit(0)
                forked += 1
        except OSError:
            print("limited", forked < 64)
        PY);

    expect($run->stdout)->toContain('limited True');
});

it('has no network', function () {
    $run = runPython(<<<'PY'
        import socket
        try:
            socket.create_connection(("1.1.1.1", 80), timeout=2)
            print("connected")
        except OSError:
            print("blocked")
        PY);

    expect($run->stdout)->toBe("blocked\n");
});

it('can only write to /tmp', function () {
    $run = runPython(<<<'PY'
        for path in ("/etc/pwned", "/usr/pwned", "/pwned"):
            try:
                open(path, "w").write("x")
                print("wrote", path)
            except OSError:
                print("denied", path)
        open("/tmp/ok", "w").write("x")
        print("tmp ok")
        PY);

    expect($run->stdout)->not->toContain('wrote')
        ->and($run->stdout)->toContain('tmp ok');
});

it('stops a program that uses too much memory', function () {
    $run = runPython('x = bytearray(512 * 1024 * 1024)', memoryMb: 64);

    expect($run->succeeded())->toBeFalse();
});

it('cuts an endless output', function () {
    $run = runPython("while True: print('x' * 1000)", timeLimitMs: 5000);

    expect($run->outputTruncated)->toBeTrue()
        ->and(strlen($run->stdout))->toBeLessThanOrEqual(config('sandbox.output_limit_bytes'));
});

it('runs JavaScript', function () {
    if ($reason = sandboxUnavailable(config('sandbox.images.javascript'))) {
        $this->markTestSkipped($reason);
    }

    $run = app(SandboxRunner::class)->run(CodeLanguage::JavaScript, "console.log(require('fs').readFileSync(0, 'utf8').trim() * 2)", "21\n", 2000, 128);

    expect($run->stdout)->toBe("42\n");
});

it('does not mistake a program exiting with 125-127 for a Docker failure', function (int $exitCode) {
    // Not a timing test: a wide limit, so a slow container start is not killed (137).
    $run = runPython("import sys; sys.exit({$exitCode})", timeLimitMs: 10_000);

    expect($run->succeeded())->toBeFalse()
        ->and($run->exitCode)->toBe(1);
})->with([125, 126, 127]);

it('stops by itself when the worker dies before it can kill it', function () {
    // Start a run whose CLI gets killed after 1 s, as if the worker were SIGKILLed: no `docker kill`.
    Process::timeout(1)->input('')->run([
        config('sandbox.docker_binary'), 'run', '--rm', '-i', '--init', '--pull', 'never', '--network', 'none',
        '--label', 'elearning.sandbox=1',
        '--env', 'SANDBOX_CODE='.base64_encode('while True: pass'),
        '--env', 'SANDBOX_TIMEOUT=2',
        config('sandbox.images.python'),
    ]);
})->throws(ProcessTimedOutException::class)
    ->after(function () {
        sleep(4); // limit 2 s + margin for the daemon to remove it
        expect(leftoverSandboxes())->toBe('');
    });
