# Tier 1 handoff for Developers A and B

Developer A’s workspace integrates Developer B’s identity, employee lifecycle, server-sent events, and governance contracts through T1-06. The local implementation follows the proposed permission matrix. Product-owner approval and hosted staging acceptance are still open. [Tier 1 implementation plan](../MY-CONNECT-IMPLEMENTATION-PLAN.md#tier-1-enterprise-foundation)

## What each role can do

| Role | Directory | Organization structure | Workforce and governance |
| --- | --- | --- | --- |
| Super Admin | Everyone in the organization | Edit the organization name and IANA time zone. Create, edit and remove branches, departments and teams. | Appoint Branch Admins, manage staff, invite a second Super Admin, review administrator status and inspect the audit trail. |
| Branch Admin | Own branch | View the branch and manage its departments and teams. | Invite, move and offboard Team Leaders and Employees within the branch. Read authorized membership history. |
| Team Leader | Own team | View the assigned team, its branch and its department if assigned. | View the team directory. |
| Employee | Own record | See the branch and team on the employee’s workspace. | View the personal directory entry. |

The API applies these boundaries to collections and direct resource reads. The browser builds navigation from the permissions returned by `GET /api/v1/me`. An employee save conflict reloads the current revision for review. Offboarding and access changes also reach already-open workspaces through Developer B’s stream. [Shared access policy](../api/app/Identity/WorkforceAccess.php) · [API contract](../contracts/openapi.yaml)

## Organization operations

Provision the tenant and first administrator with `workforce:bootstrap`. An operator can cancel an unused bootstrap with `php artisan workforce:cancel-bootstrap <organization_id> "<reason>"` while it has only its original unaccepted invitation and no branches or privileged activity. The cancellation invalidates the invitation and retains an audit entry. [Identity and workforce runbook](identity-workforce.md)

Existing teams retain their branch and can operate without a department. Administrators can assign a team to a department in the same branch. Removing a branch, team or department requires its current revision and a reason. The API returns `STRUCTURE_IN_USE` for linked records or membership history. Organization settings and hierarchy mutations write the target, actor, scope, time and reason to the audit trail. [Organization API](../api/app/Http/Controllers/OrganizationController.php)

## Verification on 8 December 2026

| Check | Local evidence |
| --- | --- |
| API and policy | 25 PHP tests passed with 683 assertions on SQLite. The route inventory checks every protected Tier 1 endpoint for all four roles, anonymous sessions and inactive employees. Separate cases compare list and direct visibility across teams, branches and tenants. |
| Browser integration | Three Tier 1 journeys passed through an HTTPS gateway, Laravel, Next.js, a queue worker and local SMTP. They exercised structure CRUD, role navigation, employee conflict recovery, administrator enrollment and recovery, scoped audit, open-stream revocation and concurrent administrator deactivation. |
| Earlier workspaces | Six isolated Phase 0 browser tests passed, covering fixture and API parity for each role, CSRF, offboarding and mobile keyboard navigation and accessibility. |
| Upgrade and rollback | A populated pre-hierarchy SQLite fixture retained all four teams and eleven employees after migration. Foreign-key checks passed, and a structure audit target survived rollback and reapplication. |
| Build and contract | PHP style, web lint, TypeScript, the Next.js production build and repeatable OpenAPI type generation passed. |

Use the repository workflow to repeat the browser checks with MySQL and Redis. Run the Tier 1 tests on a clean installation with demo sessions disabled. The Phase 0 browser tests use an explicitly enabled, seeded fixture. [Browser tests](../web/e2e/tier1.spec.ts) · [API policy tests](../api/tests/Feature/OrganizationWorkspaceTest.php) · [Local and staging commands](../README.md#verification)

## Next steps

**Update for the 9 December integration.** Super Admins are the designated matrix reviewers. The branch CRM directory, lead profiles, timeline, encrypted contacts and private phone index are implemented. The staging-profile GitHub Actions job exercises the joint acceptance scenarios on each reviewed commit. Record the Super Admin’s review decision separately from the automated test result. [Branch CRM and staging acceptance](branch-crm.md)

1. **Developer A** takes the role matrix and the staging job’s branch edit, scope denial and stale-save evidence to a Super Admin for sign-off. The next implementation ticket is T2-02 for stages, sources and other lead catalogs.
2. **Developer B** retains the staging job’s SMTP, recovery and live-revocation results with the reviewed SHA. Repeat delivery and recovery on the organization’s persistent pilot host when its gateway and external relay are provisioned. The next implementation ticket is T2-03 for import preview and idempotent commit. [Governance runbook](revocation-governance.md)
3. **Both developers** agree how imports should flag ambiguous same-branch phone matches and repeat enquiries before connecting the import worker to the new CRM records. [Tier 2 implementation plan](../MY-CONNECT-IMPLEMENTATION-PLAN.md#tier-2-crm-and-lead-operations)
