# Annual Project - Code Learning Platform

ESGI 3IWJ annual project (2025-2026) by Lucas, Sorya and Yohan.

A self-hostable SaaS platform for learning to code. Courses combine indexed videos, written lessons and code exercises that are run and graded automatically. Teachers get indicators showing where their students get stuck.

## Business problem

Learning to code from videos is often passive:

- You cannot find a specific passage in a video.
- Questions are not linked to the exact moment of the video they are about.
- Exercises are corrected by hand, so feedback is slow.
- Tools are scattered (video platform, online editor, LMS), and the teacher does not know where students drop off or fail.

## Solution

The platform brings these uses together around three pillars:

- **Indexed video:** videos are transcribed automatically, searchable down to the second, and can be commented at a precise timecode.
- **Executed exercises:** student code runs in an isolated container and is graded automatically by tests.
- **Teachers see where students get stuck:** drop-off curve per video, failure rate per exercise.

## Actors

- **Student:** follows a path of lessons, watches videos, searches transcripts, comments at a timecode, submits exercises and follows their progress.
- **Teacher:** creates and manages courses, lessons, videos, exercises and tests, defines prerequisites, answers comments and reads the analytics of their courses.
- **Administrator:** manages users, courses, comment moderation and the quotas of their organisation.

## Main features

- Authentication and roles.
- Multi-tenant organisations with data isolation.
- Course catalogue with categories.
- Lessons with video (HLS streaming), text content and exercises.
- Automatic video transcription and full-text search.
- Comments linked to a video timecode, with teacher replies.
- Code exercises run in a sandbox and graded automatically.
- Quizzes and learning paths with prerequisites between lessons.
- Student progress tracking.
- Analytics dashboard for teachers.
- Responsive interface for desktop and mobile.

## Business rules

- A user must be logged in to comment, submit code or access private content.
- A course must contain at least one lesson before it is published.
- A lesson can contain a video, text, an exercise, or any combination of the three.
- A video is only visible once its transcoding is finished.
- A lesson stays locked until its prerequisites are validated; prerequisites cannot form a cycle.
- Submitted code only runs in an isolated sandbox, with no network and with CPU, memory and time limits.
- Comments must follow moderation rules.
- Teachers can only edit their own courses, unless they are an administrator.
- The data of an organisation is never accessible from another organisation.
- Each organisation has quotas (video storage, code executions).

## Tech stack

| Layer           | Choice                                                                                                                                   |
|-----------------|------------------------------------------------------------------------------------------------------------------------------------------|
| Backend         | **Laravel** (PHP)                                                                                                                        |
| Frontend        | Blade templates + **Livewire** and Alpine.js, styled with **Tailwind CSS**, built with Vite (no React, Vue or Angular, per the syllabus) |
| Database        | **PostgreSQL**: application data, the job queue and full-text search                                                                     |
| Background jobs | Laravel queues with the `database` driver, one worker per queue                                                                          |
| File storage    | Garage (S3-compatible) through Laravel's `s3` disk                                                                                       |
| Video           | ffmpeg → HLS streaming, played with hls.js                                                                                               |
| Transcription   | Whisper (whisper.cpp, on CPU)                                                                                                            |
| Code sandbox    | Ephemeral Docker containers with no network and CPU/memory/time/process limits                                                           |
| Reverse proxy   | Caddy (automatic HTTPS)                                                                                                                  |
| Infrastructure  | Docker + `compose.yml`, on a 5-10 €/month VPS. No paid services.                                                                         |
| Quality         | Pest (tests), Laravel Pint (code style), Larastan (static analysis), run in CI                                                           |

The detailed decisions are recorded in [docs/adr/](docs/adr/) (#3).

## Architecture

Transcoding, transcription and code execution are three kinds of jobs in **a single queue system**: one `jobs` table in PostgreSQL, with a named queue for each kind of job. One architecture, three features.

```mermaid
flowchart TB
    browser([Browser]) -->|HTTPS| caddy[Caddy]
    caddy --> app[Laravel app<br/>Blade + Livewire]
    app -->|dispatch| queue[[jobs table<br/>three named queues]]
    queue --> transcoding & transcription & sandbox
    subgraph workers [Queue workers]
        direction LR
        transcoding[transcoding<br/>ffmpeg → HLS]
        transcription[transcription<br/>Whisper]
        sandbox[sandbox<br/>run student code]
    end
    sandbox -->|docker socket proxy| runner[Ephemeral container<br/>no network, CPU/RAM/time limits]
    scheduler[Scheduler<br/>analytics, pruning]
    subgraph storage [Storage]
        direction LR
        pg[(PostgreSQL<br/>data, jobs, search)]
        garage[(Garage<br/>videos, HLS)]
    end
    app --> storage
    workers --> storage
    scheduler --> storage
```

- The app saves a row (a video, a submission) and dispatches its job in the same transaction.
- Workers take jobs with `SELECT ... FOR UPDATE SKIP LOCKED`, so two workers never take the same job.
- Each named queue has its own worker. A long transcription never delays a student waiting for their code result.
- The interface shows the status stored on the row (`videos.status`, `submissions.status`), refreshed with Livewire polling (the syllabus does not allow WebSockets).

## Data model

See [docs/data-model.md](docs/data-model.md): diagrams of every table and the reasons behind each abstraction (shared database with an `organization_id` global scope, roles on memberships, lessons with optional typed content, timed transcript segments, prerequisites as a graph, one queue).

## Design

The user interface and main user journeys were designed using wireframes and mockups.

- [View the wireframes on Figma](https://www.figma.com/design/xLC0P3Rt3pnTn2OAXl2n8I/Projet-Annuel?node-id=0-1&t=TwCPBx1rBKPEVUrB-1)
  - Visitor and student journeys: screens 01–14, 26–30, 33–38
  - Teacher journey: screens 15–21, 31, 39, 41 (lesson editor), 43–44 (mobile)
  - Admin journey: screens 22–24, 32, 40, 42–42b (course list and deletion), 45–46 (mobile)
  - Shared states (loading, empty, errors, confirmations): screen 25
  - Clickable prototype: open the wireframes page and press ▶ Present
- [View the mockups on Figma](https://www.figma.com/design/xLC0P3Rt3pnTn2OAXl2n8I/Projet-Annuel?node-id=19-2&t=ofacA7ZuV4obei40-1)
- [View the design system on Figma](https://www.figma.com/design/xLC0P3Rt3pnTn2OAXl2n8I/Projet-Annuel?node-id=41-154&t=NRwgs3noAcNAJRJ8-1)

## Scope

- **MVP (29/11/2026):** authentication and roles, courses and lessons, complete video pipeline, comments, progress, deployed over HTTPS.
- **V1 (final delivery, 13/12/2026):** sandbox and automatic grading, transcription and search, timecoded comments, prerequisites, analytics, multi-tenant.
- **Extensions if time allows:** spaced repetition, chaptering, plagiarism detection, billing.

If time runs short, secondary features are reduced without touching the core of the project: the video pipeline and code execution.

## Risks

- **Transcription without a GPU:** Whisper runs on CPU, so slowly. The queue makes it asynchronous, and we measure and document the transcription time per hour of video.
- **Sandbox security:** a container shares the host kernel. Hardening: non-root user, read-only file system, no network, seccomp, CPU/memory/time limits, process limit (`--pids-limit`), gVisor as an option.

## Syllabus requirements

| Requirement | How we meet it |
|---|---|
| Agile project management with a tracking tool | One-week sprints on a [GitHub Project board](https://github.com/users/lucaszebre/projects/12) |
| Git with a branch workflow | Lightweight Gitflow, protected `main` and `develop`, reviewed pull requests |
| Wireframes and mockups | Figma: wireframes, mockups and design system, see [Design](#design) (#4, #5, #6) |
| Justified SQL data model | [docs/data-model.md](docs/data-model.md) |
| Responsive interface without React, Vue or Angular | Blade + Livewire |
| Backend with business logic | Laravel: policies, actions, jobs |
| Docker and `compose.yml` | Every service containerised, dev and production |
| Public deployment with a domain and SSL | VPS + Caddy (Let's Encrypt) |
| Security (CSRF, SQL injection, XSS, secrets) | Laravel CSRF middleware, Eloquent parameter binding, Blade escaping, no secrets in the repository; audit and ZAP scan in [docs/security.md](docs/security.md) |

Bonus points we are aiming for: advanced authentication (#47), observability (#48), SEO (#49), deployment automation (#50), clustering (#51).

## Getting started

Requirements: Docker Desktop (Compose v2). No local PHP or Node needed.

```sh
cp .env.example .env        # PowerShell: Copy-Item .env.example .env
docker compose up -d --build
docker compose exec app php artisan db:seed    # demo data, run once
```

The first start takes a few minutes (image build, `composer install`, `npm ci`). The `app` container generates `APP_KEY` and runs the migrations by itself. Follow it with `docker compose logs -f app` ; `docker compose ps` shows the health of each service.

| Service                      | URL                                                             |
|------------------------------|-----------------------------------------------------------------|
| Application                  | http://localhost:8000 (health: `/up`)                           |
| Vite dev server (hot reload) | http://localhost:5173                                           |
| Mailpit (dev emails)         | http://localhost:8025                                           |
| S3 API (Garage)              | http://localhost:3900 (no web console; credentials from `.env`) |

Useful commands:

```sh
docker compose exec app composer test            # Pest, on the app_testing database
docker compose exec app ./vendor/bin/pint --test
docker compose exec app php artisan <command>
docker compose restart queue queue-transcoding queue-transcription   # after changing job code
docker compose down                              # stop (data kept)
docker compose down -v                           # stop and delete all data volumes
```

Notes:
- PostgreSQL, the Vite dev server and the S3 API are published on `127.0.0.1:5432`, `5173` and `3900`. If those ports
are already taken, set `FORWARD_DB_PORT` / `FORWARD_VITE_PORT` / `FORWARD_S3_PORT` in `.env` (and `APP_PORT` for the
application).
- On its first start the `garage` container creates the storage layout, the bucket and the access key by itself (`docker/garage/entrypoint.sh`). The access key ID must be `GK` + 24 hex characters, the secret 64 hex characters, and `AWS_DEFAULT_REGION` must equal `s3_region` in `docker/garage/garage.toml`.
- Three queue workers run: `queue` for short jobs (`default`), `queue-transcoding` and `queue-transcription` (`database_long` connection). One worker per long queue, so a transcription never holds up a transcoding (ADR-0006).
- Inside the containers the services are reached by name (`postgres`, `garage`, `mailpit`); these overrides live in `compose.yml`, so `.env` can keep `127.0.0.1` values for tools run on your machine.
- Production uses the `app` and `web` targets of the `Dockerfile` (code baked in, no bind mounts).

## Operations

Production (https://codecampus.fun) is deployed from `develop` on every merge and checked from outside the VPS by a scheduled GitHub workflow; an outage opens an `incident` issue assigned to the team. GitHub runs scheduled workflows late or skips them, so the checks can be hours apart. Deploys, monitoring and incident steps: [docs/operations.md](docs/operations.md).

## Documentation

| Document | Content |
|---|---|
| [docs/business-document.md](docs/business-document.md) | Business document, 2 pages (PDF: [docs/business-document.pdf](docs/business-document.pdf)) |
| [docs/data-model.md](docs/data-model.md) | Data model and the reasons behind it |
| [docs/adr/](docs/adr/) | Architecture decision records (stack, queue, storage, deploys, tenant boundaries) |
| [docs/sandbox-security.md](docs/sandbox-security.md) | Threat model of the code sandbox |
| [docs/security.md](docs/security.md) | Security audit, ZAP scan and known limits |
| [docs/transcription-benchmark.md](docs/transcription-benchmark.md) | Whisper.cpp transcription benchmark |
| [docs/operations.md](docs/operations.md) | Deploys, monitoring and incident steps |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Branches, commits, reviews and releases |

## Deliverables

- Business document (2 pages): [docs/business-document.pdf](docs/business-document.pdf), source in [docs/business-document.md](docs/business-document.md).
- Wireframes and mockups.
- SQL data model and its justification.
- Source code in this repository.
- Docker configuration.
- Deployed application with a public URL and SSL, available the week before and the week after the final presentation.
- Final presentation: a 30-minute live demonstration.

Final delivery: Sunday 13/12/2026, 23:59.

## Team

| Member | GitHub |
|---|---|
| Lucas | [@lucaszebre](https://github.com/lucaszebre) |
| Sorya | [@Paulineente](https://github.com/Paulineente) |
| Yohan | [@YohanetYoyo](https://github.com/YohanetYoyo) |

Everyone works on frontend, backend and infrastructure, as the syllabus requires.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the branch workflow, commit conventions, Definition of Done and sprint organisation. Tasks are tracked on the [project board](https://github.com/users/lucaszebre/projects/12).
