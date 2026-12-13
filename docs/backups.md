# Backups

Part of #45. What is saved, where, and how to restore it.

## What is saved

| Data | Saved | How |
|---|---|---|
| PostgreSQL (accounts, organisations, courses, progress, comments, submissions…) | **Yes**, every night | `backup` service of `compose.prod.yml` |
| Object storage (Garage: uploaded videos, HLS segments, subtitles) | **No, not yet** | see [Not covered yet](#not-covered-yet) |
| The production `.env` | By hand | keep a copy outside the VPS (see `docs/operations.md`) |

## The nightly database backup

The `backup` service (`docker/backup/backup.sh --loop`) runs every day at `BACKUP_HOUR` (03:00 UTC by default):

1. `pg_dump` of the database into `backups/db/<database>-<UTC date>.dump` (PostgreSQL custom format), in the project directory on the VPS.
2. **Restore check:** the dump is restored into a scratch database `<database>_restore_check`, its number of tables is compared with the live database, then the scratch database is dropped. A dump that cannot be restored counts as a failed backup.
3. Only then, dumps older than `BACKUP_KEEP_DAYS` (14 by default) are deleted. A failed night never deletes anything.

The dumps contain personal data: they are readable by their owner only (mode 600). They belong to the owner of the `backups/` directory, which `scripts/deploy.sh` creates as the deploy user, so they can be copied without `sudo`.

`backups/last-backup.txt` holds the result of the last run:

```
ok 20261209-030000 app-20261209-030000.dump 1.2M, 32 tables, 41 users restored
FAILED 20261210-030000: exit code 1, see docker compose logs backup
```

### Checking it on the VPS

```sh
cat backups/last-backup.txt                                   # last result
ls -lh backups/db/                                            # the dumps kept
docker compose -f compose.prod.yml logs --tail=50 backup     # details of each run
docker compose -f compose.prod.yml exec backup sh /backup/backup.sh --once   # a backup now
```

### Starting it

`scripts/deploy.sh` starts the service on every deploy. The first deploy after this change still runs the previous `deploy.sh` (it is read before `git checkout`), so start it once by hand, or wait for the next deploy:

```sh
mkdir -p backups && docker compose -f compose.prod.yml up -d backup
```

### Copying the dumps off the VPS

A backup on the same disk does not survive the loss of the VPS. From another machine:

```sh
rsync -av <user>@<vps>:<project directory>/backups/db/ ./codecampus-backups/
```

## Restoring

`scripts/restore-db.sh`, run on the VPS from the project directory.

**Look at a backup (production untouched):**

```sh
scripts/restore-db.sh backups/db/app-20261209-030000.dump
```

It restores into a new database `<database>_restored` and prints its number of users. Inspect it with `docker compose -f compose.prod.yml exec postgres psql -U <user> -d <database>_restored`, then drop it with `dropdb`.

**Replace the production database** (after a bad migration, a wrong deletion…):

```sh
scripts/restore-db.sh backups/db/app-20261209-030000.dump --replace-live
```

It asks you to type the database name, stops the app and the workers, drops and restores the database, and starts them again. Everything written since that dump is lost. The app is unavailable during the restore (a few seconds for a small database). Then open the site and log in.

### Restore drill

Before the presentation, and after any change to the backups:

1. `cat backups/last-backup.txt` shows `ok` from last night.
2. `scripts/restore-db.sh backups/db/<latest>.dump`: the restored copy has users.
3. Drop the `_restored` database.
4. Note the date and the result in #45.

## Not covered yet

- **Videos (Garage).** Losing them means re-uploading the videos; the transcoding and transcription jobs then run again. Mirroring the bucket onto the same disk doubles the space videos take: check `df -h` on the VPS first. Options: `rclone sync` of the bucket to another machine or to a storage provider, run by the same kind of service.
- **Off-site copy.** The dumps stay on the VPS until someone copies them (see above). An automatic copy needs a destination outside the VPS: to decide.
- **Alerting on a failed backup.** A failure is only visible in `backups/last-backup.txt` and the service logs; the uptime checks (`docs/operations.md`) cannot see it.
