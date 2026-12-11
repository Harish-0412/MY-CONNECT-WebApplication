# Tier 5–7 final UAT checklist

Status key: PASS = evidence executed; BLOCKED = requires unavailable environment/dependency; NOT TESTED = no claim made.

| Area | Procedure | Expected result | Status |
| --- | --- | --- | --- |
| Super Admin | Sign in with a verified account; open organization report, drill-down, export, audit, privacy and authorized recording workflow | Organization-wide scope only; export/playback access is audited | BLOCKED |
| Branch Admin | Use Branch A account; access reports/exports/CRM, then request Branch B IDs/filters directly | Branch A succeeds; Branch B is 403/404 and cannot export | BLOCKED |
| Team Leader | Use Team A account; inspect team dashboard/tasks, then request Team B filters/records | Assigned team only | BLOCKED |
| Employee | Use assigned-lead account; open workspace/history/follow-up, then request another employee's lead/call/recording endpoints | Own permitted work only; no recording metadata/URL/existence | BLOCKED |
| Reporting | Seed only synthetic calls/leads/tasks; compare dashboard totals, drill-down totals, date boundaries and historical snapshots | Aggregates match source rows and timezone boundaries | BLOCKED |
| Exports | Request CSV/XLSX as each role; inspect scope and formula-like values | Correct scope, queued/private delivery, neutralized formulas, expiry/audit | BLOCKED |
| Calling | Use fake/sandbox provider; test duplicate/out-of-order events and pending disposition | One durable call, no duplicate follow-up, access remains scoped | BLOCKED |
| Privacy | Run synthetic opt-out, hold, erasure, restore-preparation paths | Backend state drives confirmation; suppression/hold/audit correct | BLOCKED |
| Accessibility | Keyboard navigation, focus, labels, errors, dialogs, 200% zoom and narrow viewport for sign-in/workspace/report/export | No keyboard trap; named controls and usable responsive states | NOT TESTED |
| Monitoring | Trigger safe synthetic failed-job, queue-delay, stale-event and API-error signals | Alert is actionable and contains no PII/credentials | BLOCKED |

Executed non-UAT checks: Compose configuration validation PASS; diff whitespace validation PASS. No role UAT or browser test has passed in this environment.
