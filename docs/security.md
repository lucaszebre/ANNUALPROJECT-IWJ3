# Security

How the platform handles the risks the syllabus names (CSRF, SQL injection, XSS, exposed secrets), plus access control, tenant isolation and uploads. Every claim points to the code that backs it. Audit of `develop` on 13/12/2026 (#42).

Related documents: [ADR 0011, authorisation and tenant boundaries](adr/0011-authorization-and-tenant-boundaries.md), [sandbox security](sandbox-security.md), [operations](operations.md).

## Summary

| Risk | Status | Where |
|---|---|---|
| CSRF | Protected | Laravel's `VerifyCsrfToken` on every web route, no exclusion |
| SQL injection | Protected | Eloquent and bound parameters; no user input in raw SQL |
| XSS | Protected | Blade escaping; Markdown rendered with raw HTML stripped; CSP |
| Exposed secrets | Protected | No secret in the repository; Gitleaks + GitGuardian in CI; `APP_DEBUG` off in production |
| Access control / IDOR | Protected | A policy on every write route and Livewire action; tenant global scope |
| Code execution | Isolated | Ephemeral Docker container, no network, CPU/RAM/time/PID limits ([sandbox-security.md](sandbox-security.md)) |

The OWASP ZAP baseline scan of production found **no High alert and 4 Medium alerts, all about the CSP** (details below). The open points are in [Known limits and follow-ups](#known-limits-and-follow-ups); none is high severity.

## CSRF

- The `web` middleware group checks the CSRF token on every `POST`, `PUT`, `PATCH` and `DELETE`. No route is excluded: there is no `validateCsrfTokens(except: …)` or `withoutMiddleware` in `bootstrap/app.php`, `routes/` or `app/`.
- Every route that changes data uses `POST`, `PUT` or `DELETE`. The two `GET` routes with side effects only touch the user's own session: `/post-login` picks one of the user's organisations (`OrganizationSelectionController`), `/courses/{course}/start` only redirects (`CatalogController::start`).
- Livewire sends the token with each request. The JSON calls in `resources/js/app.js` (video upload) send `X-CSRF-TOKEN`.
- Cookies are `Secure` and `SameSite=Lax`; the session cookie is also `HttpOnly`. `XSRF-TOKEN` is readable by JavaScript on purpose: that is how the front end sends the token back.

## SQL injection

- Queries go through Eloquent or the query builder, which bind every value.
- Every raw fragment (`selectRaw`, `whereRaw`, `orderByRaw`, `DB::raw`) is either constant SQL or uses `?` placeholders. The searches with `ilike` bind the term and escape `%` and `_` (`Admin/UserController`, `Admin/CourseController`, `CatalogController`).
- Full-text search binds the terms; the search configuration name comes from an enum, not from the request (`TranscriptSegment`).
- No `orderBy()` takes a column name from the request.

## XSS

- Blade's `{{ }}` escapes everything. There are only two `{!! !!}` in the views:
  - lesson content, rendered by `App\Support\Markdown::toSafeHtml()`: CommonMark with `html_input => strip` and `allow_unsafe_links => false`, so raw HTML and `javascript:` links are dropped;
  - `components/icon.blade.php`, which inlines an SVG whose name is a constant in the views.
- The only `x-html` (Markdown preview in the lesson editor) receives the same sanitised HTML from `MarkdownPreviewController`.
- Toasts and comments are shown with `x-text` or `{{ }}`. `@js` is only used to pass data to Alpine.
- Hidden data never reaches the browser: `QuizChoice` hides `is_correct`, `Exercise` hides `solution_code`, and the exercise editor only shows the visible tests.

## Mass assignment

- Every model declares its `#[Fillable]` attributes; none uses `$guarded = []` or `Model::unguard()`.
- Controllers pass `$request->validated()`, never `$request->all()`.
- `organization_id` is set by the `BelongsToOrganization` trait when a row is created, from the current organisation, so a request cannot move data to another organisation.

## Access control and tenant isolation

- Every write route checks a policy, either in its Form Request's `authorize()` or with `Gate::authorize()` in the controller. The admin panel adds `can:administer` on the whole `/admin` group, and each action checks its policy again.
- Every Livewire action that writes data calls `Gate::authorize()` on each call (`LessonComments`, `CommentModeration`, `ExerciseEditor`, `ExerciseForm`), not only in `mount()`.
- A teacher can only change their own courses; an admin of the organisation can change all of them (`CoursePolicy`, `LessonPolicy`).
- Tenant tables carry `organization_id` and use a global scope on the current organisation (`OrganizationScope`, ADR 0011). A resource of another organisation is a 404, never a 403, so its existence does not leak. `memberships` is not scoped: the admin actions filter it on the current organisation explicitly.
- Videos are in a private bucket. The player gets signed URLs, generated only after the lesson's policy check (`VideoPlaylistController`).

## Secrets

- No secret is in the repository: only `.env.example` with placeholders. The production `.env` lives only on the VPS, with a copy in the team's shared password manager ([operations.md](operations.md)).
- CI runs Gitleaks on the whole history and GitGuardian on every pull request.
- `APP_DEBUG` is `false` by default (`config/app.php`) and forced off in the production image (`Dockerfile`, `compose.prod.yml`), so errors never show stack traces or environment values.

## Authentication

- Login: 5 attempts per minute per email and IP (`FortifyServiceProvider`). Caddy passes the real client IP to PHP-FPM.
- Registration: 5 "email already taken" answers per minute per IP (`CreateNewUser`), and 30 attempts of any kind per minute per IP against bulk sign-ups (`ThrottleAuthForms`, limiter in `FortifyServiceProvider`). Only the taken-email error tells whether an account exists, so only it gets the tight limit: a class registering together from one IP is not blocked.
- Registration still answers "email already taken". The tight limit above keeps probing for accounts slow.
- Email verification (#128): new users receive a signed verification link through Laravel Fortify. An account cannot accept an organisation invitation until its email address is verified (`MustVerifyEmail` on `User`, `verified` middleware on `invitations.accept`).
- Changing an email address resets `email_verified_at` and sends a new verification notification. The new address must be verified before the user can accept an invitation.
- Password reset links: 5 requests per minute per IP (`ThrottleAuthForms`).
- Passwords: at least 12 characters with upper case, lower case and a number (`PasswordValidationRules`). Guesses of the current password on the profile forms are limited (`LimitsCurrentPasswordGuesses`).
- Password reset: the response does not say whether the email exists, and the broker sends at most one link per email every 60 s (`config/auth.php`).
- Changing or resetting the password logs out every other session of the user, including "remember me" cookies (`AuthenticateSession` in the `web` group, `bootstrap/app.php`). The session that changed the password stays logged in.

## Uploads

- The browser uploads the video straight to the storage with a signed URL. The server picks the path and keeps it in the session; the client only chooses the type, from a list (`CreateVideoUploadRequest`).
- The real file size is checked on the storage before the video is created; a file that is too large is deleted (`LessonVideoUploadController::store`). With #123, the organisation's storage quota (#40) is checked at both steps too.

## HTTP headers (production)

Set by Caddy in `docker/caddy/Caddyfile.prod`:

- `Strict-Transport-Security: max-age=31536000; includeSubDomains`
- `Content-Security-Policy`: `default-src 'self'`, `object-src 'none'`, `frame-ancestors 'none'`, `base-uri 'self'`, `form-action 'self'`
- `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`
- `Permissions-Policy` (camera, microphone, geolocation, payment and USB off) and `Cross-Origin-Opener-Policy: same-origin`, added with this audit.

## OWASP ZAP baseline scan

`zap-baseline.py` (passive scan, 2-minute spider) against https://codecampus.fun on 13/12/2026:

**No High alert; 4 Medium, all on the Content-Security-Policy; the rest Low or informational; 57 checks passed.** (The baseline reports every rule as a warning by default, so its own "0 failures" line says nothing about severity.) The alerts:

| Warning | Answer |
|---|---|
| Medium: CSP `script-src 'unsafe-inline' 'unsafe-eval'`, `style-src 'unsafe-inline'` | Needed by Alpine.js and Livewire (expressions in attributes). Known limit, see below (#132). |
| Medium: CSP wildcard directive (`img-src`, `connect-src`, `media-src` allow `https:`) | Videos and thumbnails come from the storage on its own sub-domain. To narrow to that host (#132). |
| Permissions-Policy header not set | Added with this audit. |
| Cross-Origin-Opener-Policy missing | Added with this audit. |
| Cross-Origin-Embedder-Policy / Resource-Policy missing | Not set: `require-corp` would block the video segments from the storage sub-domain. |
| Cookie without `HttpOnly` (`XSRF-TOKEN`) | On purpose: JavaScript reads it to send the CSRF token. The session cookie is `HttpOnly`. |
| Big redirect (`/forgot-password`) | Laravel's redirect page; it holds no sensitive data. |
| Informational (authentication request, session management, cache headers, modern web app) | Detection notes, nothing to fix. |

## Known limits and follow-ups

None of these is high severity. Each has an issue for after the delivery.

1. **CSP allows inline scripts and `eval`** (#132). Alpine and Livewire need it. Livewire's CSP-safe build would remove `unsafe-eval`, but every `x-data` expression would have to move to registered components.
2. **The media files are not checked beyond their declared type** (#126). ffmpeg and ffprobe detect the format from the content. Forcing `-protocol_whitelist file` on every call and refusing a file whose `format_name` is not mp4/mov, Matroska or WebM would close the remaining attack surface of crafted media files.
3. **A signed upload URL stays valid 60 minutes** (#127) (`videos.upload_url_ttl_minutes`), also after `store()` has checked the file. The transcoding job records the real size again, so the quota catches up, but a bucket lifecycle rule for unclaimed uploads and a shorter TTL would be tighter.
4. **Email verification and invitation acceptance** (#128): Fortify sends a signed verification link after registration. The `verified` middleware prevents users from accepting an organisation invitation until they have verified ownership of their email address. Changing the email address resets its verification status.
5. **Playback URLs stay valid 6 hours** (#131) (`videos.playback_url_ttl_minutes`), so a member removed from a course keeps that much access to a video they already opened.
6. **Markdown images may load from any `https:` host** (#132), so a teacher can embed a tracking pixel in a lesson.
