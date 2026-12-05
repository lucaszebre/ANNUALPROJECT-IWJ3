#!/bin/sh
# The code arrives base64-encoded in SANDBOX_CODE: the root filesystem is read-only and
# stdin is kept for the test input. Only /tmp (a small tmpfs) is writable.
# timeout stops the program even if the worker dies before it can `docker kill` the container.
set -eu
printf '%s' "$SANDBOX_CODE" | base64 -d > /tmp/main.py
unset SANDBOX_CODE
set +e
timeout -s KILL "$SANDBOX_TIMEOUT" python3 /tmp/main.py
status=$?
# SandboxRunner reads 125-127 as "Docker itself failed": never let the program return them.
case $status in 125|126|127) exit 1 ;; esac
exit $status
