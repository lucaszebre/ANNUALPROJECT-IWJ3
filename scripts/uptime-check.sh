#!/usr/bin/env bash
# Checks that production answers, from outside the VPS (run by .github/workflows/uptime.yml).
#   scripts/uptime-check.sh [site_url] [s3_url]
# Exit 0 when every check passes, 1 otherwise. Prints a Markdown report on stdout.
# A failing round is retried (ATTEMPTS, PAUSE seconds apart) so one slow answer is no outage.
set -uo pipefail

SITE_URL="${1:-https://codecampus.fun}"
S3_URL="${2:-https://s3.codecampus.fun}"
MIN_CERT_DAYS="${MIN_CERT_DAYS:-14}"
ATTEMPTS="${ATTEMPTS:-3}"
PAUSE="${PAUSE:-20}"


# check_status <name> <url> <allowed statuses, as an extended regex>
check_status() {
    local name="$1" url="$2" allowed="$3" status
    status="$(curl -s -o /dev/null --max-time 15 -w '%{http_code}' "$url")"
    if [[ "$status" =~ ^($allowed)$ ]]; then
        echo "- ✅ $name: \`$url\` answered $status"
    else
        echo "- ❌ $name: \`$url\` answered ${status/000/no response}"
    fi
}

check_certificate() {
    local host end days
    host="$(echo "$SITE_URL" | sed -E 's#^https?://([^/:]+).*#\1#')"
    end="$(echo | openssl s_client -servername "$host" -connect "$host:443" 2>/dev/null \
        | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)"

    if [[ -z "$end" ]]; then
        echo "- ❌ Certificate: could not read the certificate of $host"
        return
    fi

    days=$(( ($(date -d "$end" +%s) - $(date +%s)) / 86400 ))
    if (( days >= MIN_CERT_DAYS )); then
        echo "- ✅ Certificate: $host expires in $days days"
    else
        # Caddy renews 30 days before expiry: this means the renewal is failing.
        echo "- ❌ Certificate: $host expires in $days days (renewal failing?)"
    fi
}

run_checks() {
    # The app and PHP-FPM behind Caddy.
    check_status "Health" "$SITE_URL/up" "200"
    # A page that reads the database.
    check_status "Catalogue" "$SITE_URL/catalogue" "200"
    # Object storage (videos) behind Caddy: any answer from Garage is fine, a 5xx or nothing is not.
    check_status "Storage" "$S3_URL/" "[1-4][0-9][0-9]"
    check_certificate
}

for attempt in $(seq 1 "$ATTEMPTS"); do
    report="$(run_checks)"
    # Each check prints one line; a failed one starts with ❌.
    if ! grep -q '❌' <<<"$report"; then
        echo "All checks passed ($(date -u '+%Y-%m-%d %H:%M UTC'), attempt $attempt)."
        echo
        echo "$report"
        exit 0
    fi
    if (( attempt < ATTEMPTS )); then
        sleep "$PAUSE"
    fi
done

echo "Checks failed $ATTEMPTS times in a row ($(date -u '+%Y-%m-%d %H:%M UTC'))."
echo
echo "$report"
exit 1
