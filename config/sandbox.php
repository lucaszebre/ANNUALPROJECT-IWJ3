<?php

/*
 * Code sandbox (ADR-0006, docs/sandbox-security.md). The time and memory limits come
 * from each exercise (time_limit_ms, memory_limit_mb); the rest is the same for every run.
 */
return [

    // The docker CLI talks to docker-proxy through DOCKER_HOST, never to the socket directly.
    'docker_binary' => env('SANDBOX_DOCKER_BINARY', 'docker'),

    // Keyed by App\Enums\CodeLanguage values.
    'images' => [
        'python' => env('SANDBOX_IMAGE_PYTHON', 'elearning-sandbox-python:1'),
        'javascript' => env('SANDBOX_IMAGE_JAVASCRIPT', 'elearning-sandbox-node:1'),
    ],

    'cpus' => env('SANDBOX_CPUS', '0.5'),
    'pids_limit' => (int) env('SANDBOX_PIDS_LIMIT', 64),
    'tmpfs_size_mb' => (int) env('SANDBOX_TMPFS_SIZE_MB', 16),

    // Beyond this, the run is killed and its output cut.
    'output_limit_bytes' => (int) env('SANDBOX_OUTPUT_LIMIT_BYTES', 64 * 1024),

    // The code travels as an env var, which Linux limits to 128 KB (base64 adds a third).
    'max_code_bytes' => 64 * 1024,

    // A submission no worker picked up after this long is given up: the student can submit
    // again, and submissions:expire-stale marks it as an error. Leaves room for a queue backlog.
    'stale_after_minutes' => (int) env('SANDBOX_STALE_AFTER_MINUTES', 10),

    // A submission still running this long after a worker claimed it is given up too: the
    // worker died (RunSubmission's own timeout is 85 s).
    'stale_running_minutes' => (int) env('SANDBOX_STALE_RUNNING_MINUTES', 3),

    // Runs a student may start per minute, so one student cannot use up the organisation's
    // monthly quota (code_runs_quota_monthly) on their own.
    'runs_per_minute' => (int) env('SANDBOX_RUNS_PER_MINUTE', 5),

    // Added to the exercise time limit to cover the container start.
    'startup_grace_ms' => (int) env('SANDBOX_STARTUP_GRACE_MS', 3000),

    // Empty = Docker's default seccomp profile, which is already applied.
    'seccomp_profile' => env('SANDBOX_SECCOMP_PROFILE'),

    // Empty = runc. "runsc" once gVisor is installed on the host.
    'runtime' => env('SANDBOX_RUNTIME'),
];
