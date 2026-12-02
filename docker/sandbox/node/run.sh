#!/bin/sh
# See docker/sandbox/python/run.sh.
set -eu
printf '%s' "$SANDBOX_CODE" | base64 -d > /tmp/main.js
unset SANDBOX_CODE
exec node /tmp/main.js
