# Operations: keeping production up

Production runs on one VPS with `compose.prod.yml`, at https://codecampus.fun. It must stay up the week before and the week after the final presentation (#45).

## How production changes

- Every push to `develop` is deployed by `.github/workflows/deploy.yml`: it calls `scripts/deploy.sh` on the VPS over SSH. A merged pull request is therefore live a few minutes later.
- The deploy has no downtime: the app is rolled out with `docker rollout`, the workers are replaced, Caddy is reloaded (never restarted).
- Migrations run **before** the new code, so they must work with the version still running. Never edit a migration that has already run: add a new one.
- `main` is not deployed.
- The deploy workflow can be run again by hand: **Actions › Deploy › Run workflow** on `develop`.

## Monitoring

`.github/workflows/uptime.yml` checks production from GitHub's servers, outside the VPS. It asks for a run every 5 minutes, but GitHub runs scheduled workflows late or skips them when it is busy: in practice the checks have been hours apart (3 runs on 12 and 13 December 2026), so an outage can go unnoticed for a while. It runs `scripts/uptime-check.sh`:

| Check | URL | Passes when |
|---|---|---|
| Health | `/up` | 200: Caddy, PHP-FPM and Laravel answer |
| Catalogue | `/catalogue` | 200: a page that reads the database |
| Storage | `https://s3.codecampus.fun/` | any status below 500: Caddy reaches Garage (videos) |
| Certificate | `codecampus.fun:443` | expires in 14 days or more (Caddy renews at 30) |

A failing round is retried twice, 20 seconds apart, so a slow answer is not an outage.

**Alerts:** when the checks fail, the workflow opens an issue **"Production is down"** labelled `incident`, assigned to the three of us; GitHub sends the notification (email or app, depending on each person's settings). The run also fails, which shows in the Actions tab. When the checks pass again, the next run comments and closes the issue. One outage opens one issue.

Run the checks from your machine: `scripts/uptime-check.sh` (or `scripts/uptime-check.sh https://another-site.example`).

**Test the alert path:** **Actions › Uptime › Run workflow** with a broken `site_url` (for example `https://codecampus.fun/no-such-path`). It opens an incident; the next scheduled run closes it.

GitHub disables scheduled workflows of a public repository after 60 days without activity in it.

## When production is down

1. Look at the incident issue: which check failed?
   - **Certificate:** check that the DNS of `codecampus.fun` still points to the VPS, then `docker compose -f compose.prod.yml logs web | grep -i acme`.
   - **Everything fails, no response:** the VPS or Docker is down. Check the provider's console first.
2. On the VPS, in the project directory:
   ```sh
   docker compose -f compose.prod.yml ps                 # which service is not running or unhealthy
   docker compose -f compose.prod.yml logs --tail=100 app web postgres garage
   df -h                                                 # a full disk stops Postgres and Garage
   ```
3. Restart only what is broken: `docker compose -f compose.prod.yml up -d <service>`.
4. **A deploy broke it:** revert the pull request on GitHub (**Revert** button), get the revert reviewed and merged into `develop`: the deploy workflow puts the previous code back. By hand on the VPS, as a last resort: `git checkout <last good commit>` then `docker compose -f compose.prod.yml up -d --build`.
5. **Do not upgrade Docker or the system packages** during the presentation window: an upgrade restarts every container.
6. Write what happened and what fixed it in the incident issue before it closes.

## Around the presentation

There is no freeze: production keeps following `develop`, and every merged pull request goes live a few minutes later. Every pull request needs an approval before it is merged and runs the CI, and the uptime checks open an incident if production goes down. A deploy that breaks production is reverted as in step 4 of "When production is down".

The release pull request `develop` → `main` is tagged `v1.0.0` for the final delivery (see CONTRIBUTING.md › Releases), so `main` holds what was handed in.

## Production secrets

The production `.env` lives only on the VPS, in the project directory; it is not in git. Keep a copy somewhere safe outside the VPS (a password manager shared by the team): without it, a backup cannot be restored on a new server (`APP_KEY`, database and Garage credentials).
