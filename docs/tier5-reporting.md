# Tier 5 — Reporting and Cost

## 1. Role Access Scope
Tier 5 reuses `App\Identity\WorkforceAccess` permissions without introducing a parallel authorization system:

| Role | Branch & Team Dashboards | Employee / Campaign / Source Dashboards | Reconciliation, Billing & Rollup Admin | Export Scope |
| --- | --- | --- | --- | --- |
| `super_admin` | Organization-wide | Organization-wide | Allowed (`governance.manage`) | Organization-wide |
| `branch_admin` | Assigned branch only | Assigned branch only | Forbidden (403) | Assigned branch only |
| `team_leader` | Assigned team only | Assigned team only | Forbidden (403) | Assigned team only |
| `employee` | Forbidden (403, no `structure.read`) | Personal records only | Forbidden (403) | Personal records only |

Explicit out-of-scope filter parameters (`branch_id`, `team_id`, `employee_id`) return HTTP `403`.

## 2. Metric Definitions
All reporting periods use the organization's configured IANA timezone (`organizations.timezone`), converted to half-open UTC intervals `[startUtc, endUtc)`.

1. **Call count:** Distinct `call_sessions` in scope with `requested_at` in period. Duplicate events in `provider_event_inbox` do not create extra `call_sessions`; multi-leg transfers (`call_legs`) belong to a single `call_session`.
2. **Answer rate:** `answered_calls / call_count * 100`, where `answered_calls` have `connected_at IS NOT NULL` or `terminal_outcome = 'completed'`.
3. **Lead conversions:** Distinct scoped `crm_leads` transitioning into a converted/won stage within the reporting period (`crm_lead_events.occurred_at` in period, handling late conversions in their conversion period).
4. **Conversion rate:** `lead_conversions / leads_created * 100` for leads created in period (`0` when `leads_created = 0`).
5. **Average talk time:** `SUM(COALESCE(customer_duration_seconds, duration_seconds)) / COUNT(answered_calls with duration)`. Uses `customer_duration_seconds` first so overlapping transfer legs do not inflate talk time.
6. **Missed-call rate:** `missed_calls / call_count * 100`, where `terminal_outcome IN ('missed', 'no_answer')`.
7. **Follow-up completion:** `completed_tasks / total_tasks * 100` for `tasks` with `due_at` in period.
8. **Disposition completion:** `completed_dispositions / total_dispositions * 100` for `call_dispositions` created in period.
9. **First response time:** Average seconds between `crm_leads.created_at` and earliest `call_sessions.requested_at` per lead.
10. **Productivity:** `call_count + dispositions_completed + tasks_completed`, plus active agents and calls per agent.
11. **Lead ageing:** Average age in hours of currently open (non-converted) `crm_leads` in scope, grouped into `<24h`, `1–3d`, `3–7d`, and `7d+`.

### Attribution & Historical Moves
- `call_sessions` and `call_dispositions` snapshot `branch_id`, `team_id`, and `employee_id` at call/disposition time. Later employee transfers do not rewrite historical call attribution.
- Late-arriving provider events or corrected durations update source rows and are reflected upon `RollupService::rebuild()`, while `report_snapshots` remain immutable by `(organization_id, snapshot_type, period_from, period_to, revision)` with SHA-256 hashes.

## 3. Tier 1–4 Dependencies & Stopped/Blocked Scope
- **Inbound call routing (Tier 3):** Live inbound webhook routing is not implemented in Tier 3. Reporting & reconciliation support `direction = 'inbound'` whenever `call_sessions` exist, but live inbound telemetry remains `BLOCKED` on Tier 3.
- **Call recordings (Tier 3):** `'record' => false` in `CallService.php` means no recording storage-cost billing is estimated or reconciled.
- **Live Exotel usage/billing pull (Tier 3):** `ExotelProvider` does not pull provider billing figures and live credentials are unavailable; `provider_usage_records` accepts ingested provider records and keeps `provider_cost = null` whenever omitted.
- **CRM import workflow defects (Tier 2):** Imported leads skip `TaskWorkflow::syncLead()` (`SpreadsheetImport.php:367–387`), and ambiguous-phone imports can create duplicate contacts (`288–350`). Tier 5 reports existing `crm_leads` and `tasks` verbatim without altering Tier 2 code.
