# ADR 0011: Authorization and tenant boundaries

- Status: Accepted
- Date: 2026-11-20

## Decision

The organisation selected for the current request is the tenant context. The
`ResolveCurrentOrganization` middleware validates the selected organisation
against the authenticated user's memberships and stores it in the scoped
`CurrentOrganization` service. Policies and role gates must read the tenant
context from `app(CurrentOrganization::class)->id()`, not directly from the
session.

Queued jobs establish their organisation context with the `InOrganization`
job middleware. The middleware uses `CurrentOrganization::within()` to set the
context for the duration of the job and restore the previous context afterwards.

Policies must check both the current organisation and the user's membership in
that organisation. A teacher may manage only courses whose `owner_id` is their
user id. An administrator may manage every course in the current organisation.
Students may view only published courses in which they are enrolled. Roles
from another organisation never grant access to the selected organisation.

Comments are visible and editable by their author only while their status is
visible. Course owners and administrators may moderate comments by hiding them;
moderation does not grant permission to rewrite a student's comment.

## 403 versus 404

Use `404 Not Found` when tenant-scoped model binding cannot find a resource in
the current organisation. Use `403 Forbidden` when a resource has already been
loaded and the policy denies the user's role, enrollment, publication status,
or ownership.
