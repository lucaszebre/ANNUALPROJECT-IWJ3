#!/bin/sh
# See docker/sandbox/python/run.sh.
set -eu
printf '%s' "$SANDBOX_CODE" | base64 -d > /tmp/main.js
unset SANDBOX_CODE
set +e
timeout -s KILL "$SANDBOX_TIMEOUT" node /tmp/main.js
status=$?
# SandboxRunner reads 125-127 as "Docker itself failed": never let the program return them.
case $status in 125|126|127) exit 1 ;; esac
exit $status
