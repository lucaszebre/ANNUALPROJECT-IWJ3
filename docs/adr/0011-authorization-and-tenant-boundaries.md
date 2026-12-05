# ADR 0011: Authorization and tenant boundaries

- Status: Accepted
- Date: 2026-11-20

## Decision

The organisation selected in the session is the tenant context for a request. The
`organization.selected` middleware verifies that the authenticated user is still
a member before allowing organisation-scoped routes to continue.

Policies must check both the current organisation and the user's membership in
that organisation. A teacher may manage only courses whose `owner_id` is their
user id. An administrator may manage every course in the current organisation.
Roles from another organisation never grant access to the selected organisation.

## 403 versus 404

Use `404 Not Found` when tenant-scoped model binding cannot find a resource in
the current organisation. Use `403 Forbidden` when a resource has already been
loaded and the policy denies the user's role or ownership. Endpoints that bind
resources without tenant scoping may therefore return 403 for a foreign resource;
prefer tenant-scoped lookups where the tenant isolation layer is available.
