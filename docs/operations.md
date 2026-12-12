# Operations: keeping production up

Production runs on one VPS with `compose.prod.yml`, at https://codecampus.fun. It must stay up the week before and the week after the final presentation (#45).

## How production changes

- Every push to `develop` is deployed by `.github/workflows/deploy.yml`: it calls `scripts/deploy.sh` on the VPS over SSH. A merged pull request is therefore live a few minutes later.
- The deploy has no downtime: the app is rolled out with `docker rollout`, the workers are replaced, Caddy is reloaded (never restarted).
- Migrations run **before** the new code, so they must work with the version still running. Never edit a migration that has already run: add a new one.
- `main` is not deployed.
- The deploy workflow can be run again by hand: **Actions › Deploy › Run workflow** on `develop`.

## Monitoring

`.github/workflows/uptime.yml` checks production from GitHub's servers, outside the VPS, every 5 minutes (GitHub may run it a few minutes late). It runs `scripts/uptime-check.sh`:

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

## Freezing production for the presentation

Production follows `develop`, so freezing means not deploying. From **two days before** the presentation until it is over:

1. Merge only fixes for bugs seen in the demo, approved by the other two members.
2. Disable the deploy workflow so nothing goes live by mistake: `gh workflow disable Deploy` (or **Actions › Deploy › ⋯ › Disable workflow**). Pull requests can still be reviewed and merged.
3. To ship an approved fix during the freeze, enable the workflow, let the deploy run, check the site, disable it again.
4. After the presentation: `gh workflow enable Deploy`. The next merge deploys everything merged during the freeze.

Before the freeze, open the release pull request `develop` → `main` and tag `v1.0.0` (see CONTRIBUTING.md › Releases), so `main` holds what was presented.

## Production secrets

The production `.env` lives only on the VPS, in the project directory; it is not in git. Keep a copy somewhere safe outside the VPS (a password manager shared by the team): without it, a backup cannot be restored on a new server (`APP_KEY`, database and Garage credentials).
