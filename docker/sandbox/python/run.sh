#!/bin/sh
# The code arrives base64-encoded in SANDBOX_CODE: the root filesystem is read-only and
# stdin is kept for the test input. Only /tmp (a small tmpfs) is writable.
set -eu
printf '%s' "$SANDBOX_CODE" | base64 -d > /tmp/main.py
unset SANDBOX_CODE
exec python3 /tmp/main.py
