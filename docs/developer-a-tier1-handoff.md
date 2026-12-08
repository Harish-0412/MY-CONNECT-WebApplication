# Tier 1 handoff for Developer A

Developer B delivered T1-01 identity and T1-04 employee lifecycle. The browser workspace already exercises both through the application’s Laravel API. The next Developer A work is the shared access policy and organization management, followed by the related UI integration. Use the existing API contract, session middleware, and persisted workforce data as the starting point. [Implementation plan](../MY-CONNECT-IMPLEMENTATION-PLAN.md#tier-1-enterprise-foundation)

## What is available

| Area | Delivered behavior |
| --- | --- |
| T1-01 identity | Same-origin Sanctum sessions and CSRF, expiring one-use invitations and reset links, sign-in and sign-out, administrator authenticator enrollment and challenge, and one-use recovery codes. Password resets and scope changes invalidate earlier API sessions. The browser has sign-in, activation, enrollment, challenge, and recovery screens. |
| T1-04 workforce | Authorized employee invitation and resend, names, role and team changes, encrypted call endpoints, dated membership history, globally unique extension reservations, and deactivation. Mutations compare the employee revision. Offboarding retires the extension permanently and invalidates earlier API sessions. Employee management uses the available roles, branches, and teams returned by the API. |
| Infrastructure | A migration upgrades the Phase 0 schema and backfills existing memberships and extension reservations. The worker delivers account links over SMTP after commit. Operator commands create the first organization and initial branches and teams. The normal app starts with demo sign-in disabled. |
| Verification | Eleven PHP tests, the complete local HTTPS browser journey with a real worker and local SMTP delivery, and six isolated Phase 0 browser regression tests passed. The workflow runs the new journey with MySQL and Redis before the legacy demo regression. External staging SMTP and release acceptance are separate deployment checks. |

Start with a fresh organization and a controlled mailbox to reproduce the real role journeys. The runbook includes bootstrap commands, environment settings, and the browser acceptance command. [Identity and workforce runbook](identity-workforce.md)

## Developer A’s next work

1. **T1-02 · Extend the shared access policy.** Review the role/action/scope matrix and agree on any changes with the product owner. Reuse the existing workforce scope queries and identity-session middleware for new protected endpoints. Keep policy enforcement in the API and its queries, and use returned permissions to drive navigation. Add coverage for own work, the same team, another team in the same branch, another branch, and another organization. Exercise both list responses and direct resource requests. [Existing scope service](../api/app/Identity/WorkforceAccess.php)
2. **T1-03 · Build organization and workspace management.** Add the organization, branch, department, and team APIs and screens under the shared policy. Keep branch administrator appointment at organization scope. Use opaque server-issued identifiers and populate selectors from authorized API responses. Preserve dated employee memberships on moves. Continue to support the operator bootstrap path for a new environment. [Existing workspace UI](../web/src/components/live-workspace.tsx)
3. **T1-04 · Integrate employee management into the workspace navigation.** Reuse the implemented invitation and employee forms. Preserve the states for invited, active, and offboarded staff, and retain resend and history access where authorized. When a save gets a conflict, reload the current record and let the user review the changes before submitting again. Show endpoints only where the scoped API returns them. [Existing employee management UI](../web/src/components/workforce.tsx)
4. **Integrate the T1-05 and T1-06 contracts.** Reuse the server-sent workforce stream and its access-revoked signal in protected views. Use governance.manage and governance.audit.read to expose the administrator and audit screens. Show enrollment state from the administrator list and handle LAST_ACTIVE_SUPER_ADMIN distinctly from stale revisions. Use the durable offboarding event for later eligible-work and routing consumers. [Revocation and governance runbook](revocation-governance.md)

## Browser integration and acceptance

Read GET /api/v1/me to restore session permissions, scope, and mfa_enrollment_required. On 401, clear protected views and return to sign-in. On 403, show the action as unavailable. Treat 404 from a scoped employee read as unavailable without exposing whether the record exists elsewhere. Handle 409 by refetching the employee and retaining the server’s current revision. Mutations use the shared same-origin CSRF client. [OpenAPI contract](../contracts/openapi.yaml) · [Browser API client](../web/src/lib/api.ts)

For each change, update the OpenAPI definition and regenerate the client types. Review a staging journey together using accounts and branch or team records created through supported flows. Record the commit, the permitted action, the denied action, the visible result, and the corresponding server response. For a membership change, verify that the new scope takes effect after sign-in and that prior membership dates remain in the authorized history.

~~~sh
pnpm --dir web contract
pnpm --dir web lint
pnpm --dir web typecheck
pnpm --dir web test:e2e tier1.spec.ts
~~~
