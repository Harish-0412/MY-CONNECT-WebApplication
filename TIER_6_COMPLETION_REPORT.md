# Tier 6 completion report — production pilot and rollout

Date: 2026-12-11  
Overall gate: **NOT COMPLETE — BLOCKED/PENDING external evidence and earlier release-blocking gaps.** This report intentionally does not claim production readiness.

## Safe changes implemented

| Change | Evidence |
| --- | --- |
| Staging webhook hardening | `ExotelProvider::verifyWebhook()` now rejects callbacks in every environment unless a webhook token or IP allow-list is configured. |
| Simulation hardening | Fake call-event simulation is now limited to `local` and `testing`, even if the fake provider is selected elsewhere. |
| Tenant event isolation | `provider_event_inbox` receives an optional organization association only when its webhook unambiguously maps to a call session. Tenant inboxes filter to that organization; unassociated events remain internal operational evidence. Migration: `2026_12_11_000003_scope_provider_event_inbox.php`. |
| Import safety | CSV formula-like values beginning with `=`, `@`, `+`, or `-` are rejected before commit. |
| Regression coverage added | `TelephonyCoreTest` now asserts unmapped events are not tenant-visible; `Tier2OperationsTest` covers formula prefixes. |

## Evidence available in this workspace

- Existing Tier 1–4 audit: `TIER_1_TO_4_AUDIT_REPORT.md` (identified critical production blockers).
- Existing Tier 5 reporting documentation: `docs/tier5-reporting.md`.
- UAT and accessibility plan/results: `TIER_6_UAT_RESULTS.md`.
- Pilot feedback workflow: `TIER_6_PILOT_FEEDBACK.md`.
- Incident, recovery, privacy and rollout runbooks: `TIER_6_OPERATIONS_RUNBOOK.md`.

## Production-readiness plan and measurable targets

All testing must use isolated staging with synthetic data. The reference dataset is 10 branches, 50 teams, 500 employees, and at least 100,000 customers. These are proposed gates pending owner/provider approval, not observed capacity claims.

| Workload / metric | Proposed staging target | Required evidence |
| --- | --- | --- |
| Concurrent users / calls | Agree provider-approved limits; test at 50%, 100%, and 120% of approved concurrent-call cap | p50/p95 latency, errors, provider response, CPU/memory |
| API and call events | Sustained and burst request/event rate agreed from pilot forecast | throughput, event lag, duplicate/lost-event reconciliation |
| Imports | 100,000 synthetic records across resumable batches | duration, row errors, DB query time, queue delay, storage |
| Reports/exports | Role-scoped report/export over reference dataset | generation/download time, memory, authorization checks, expiry |
| Queues/storage/database | Forecast peak plus 30% headroom | job failures, queue age, DB latency/growth, private storage use |
| Provider/budget | Approved number plan and spend ceiling | call/recording/storage usage and alert threshold results |

For each run, retain command/procedure, environment/image/configuration, synthetic dataset version, start/end time, expected/actual, metrics, redacted evidence, and PASS/FAIL/BLOCKED result. A 100,000-row dataset alone is not capacity proof.

## Required staging exercises

1. Controlled application process, database connection, Redis, worker, scheduler, storage, provider, webhook-delay, duplicate-event, and incomplete-recording failures; verify no duplicate calls/durable-event loss/report corruption.
2. Encrypted database/private-object backup restore to an isolated environment; measure RPO/RTO and reapply outstanding erasures before access.
3. Deployment rollback with a migration compatibility review, configuration restore, worker restart, queue recovery, health check, and stale-call reconciliation.
4. Alert test for call initiation failure, unprocessed events, stale sessions, queue delay, failed jobs/imports/recordings, missed-call spike, database/storage/API failures, and reconciliation failure. Alerts must name severity, owner, safe action, and runbook link without personal data or secrets.

## Blocked acceptance items

| Acceptance item | Status | Reason / next evidence |
| --- | --- | --- |
| Four-role UAT and accessibility | BLOCKED | No staging URL, pilot users, browser-test dependencies, or evidence |
| Consent, recording and privacy walkthrough | BLOCKED | Needs approved policy decisions and provider/storage sandbox |
| Pilot feedback | PENDING | No actual pilot participants or feedback |
| Capacity/budget, recovery/failover, backup restore | BLOCKED | No isolated running stack, provider account, or monitoring access |
| Recording lifecycle/erasure and rollback | BLOCKED | Needs approved storage/provider controls and isolated restore/deploy environment |
| Alerts/observability | BLOCKED | No configured monitoring endpoint or alert receiver was supplied |
| Representative branch rollout | BLOCKED | Depends on all above and resolution/acceptance of prior audit blockers |

## Verification and preservation

Automated execution is blocked locally because the workspace has no installed `api/vendor` or `web/node_modules` and no available staging stack. Run the commands in `TIER_6_UAT_RESULTS.md` in CI/isolated staging before any rollout.

`git diff --check` passed on 2026-12-11. PHP/Composer are not available and `api/vendor`/`web/node_modules` are absent, so automated test execution remains blocked rather than being represented as passing.

### Changed-file inventory at handoff

Tier 6 changes made in this pass:

- Modified: `.env.staging.example`, `compose.staging.yaml`, `api/app/Crm/SpreadsheetImport.php`, `api/app/Telephony/CallLifecycleService.php`, `api/app/Telephony/CallService.php`, `api/app/Telephony/ExotelProvider.php`, `api/app/Telephony/TelephonyManager.php`, `api/tests/Feature/TelephonyCoreTest.php`, `api/tests/Feature/Tier2OperationsTest.php`.
- Added: `api/database/migrations/2026_12_11_000003_scope_provider_event_inbox.php`, `TIER_6_COMPLETION_REPORT.md`, `TIER_6_UAT_RESULTS.md`, `TIER_6_OPERATIONS_RUNBOOK.md`, `TIER_6_PILOT_FEEDBACK.md`.
- Deleted: none.

The worktree also contained pre-existing Tier 5/reporting changes (routes, OpenAPI, reporting backend/frontend, Tier 5 migrations/tests/documentation, and `TIER_1_TO_4_AUDIT_REPORT.md`). They were inspected and intentionally not changed by Tier 6 work.

No production deployment, provider change, destructive data operation, or real-customer test was performed. Tier 1–5 source behavior was not redesigned; changes are limited to Tier 6 safety controls, a schema addition, tests, and delivery documentation.
