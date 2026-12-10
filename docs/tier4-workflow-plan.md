# Tier 4 workflow automation: delivery plan

Tier 4 is **in progress**. The connected workspace uses persisted organization, employee, schedule, task, notification, and delivery records. The public Pages preview and Phase 0 fixture are separate demo paths and must not be used as release evidence.

## Phase 1 — Durable reminder delivery (started)

An authorized manager selects an active recipient from the scoped employee directory, enters notification content and a one-time, daily, weekly, or monthly schedule, and sets retry and optional escalation policies. The API stores the recipient and next run. A minute-based worker creates a real inbox notification and delivery log in one database transaction, advances the next run in the organization's configured time zone, and uses a unique occurrence key to prevent duplicate delivery. If the recipient is inactive or moved out of scope, delivery pauses. Cron is unavailable until its syntax, DST behavior, and execution semantics are implemented and tested.

**Exit check:** create a schedule through the connected UI, run the worker, observe one recipient inbox item and one delivery log, rerun the worker without a duplicate, and verify branch/team denial and a pause after offboarding. Test time-zone transitions and month-end recurrence before declaring this phase complete.

## Phase 2 — Work queues and assignment rules

Connect the existing persisted telephony tasks and CRM assignments to one due, overdue, completed, reassigned, and escalated queue. Store assignment policies per organization or branch, use locked transactions for reassignment, preserve the ownership snapshot, and create task-linked reminders from task due dates. Remove fixed SLA offsets in the task service once configurable rules exist. Add supervisor filters and branch override audit records.

**Exit check:** concurrent assignment workers produce one owner; task completion cancels pending reminders; reassignment changes current visibility but preserves history; no branch sees another branch's work.

## Phase 3 — Escalation and delivery operations

Use only stored escalation rules. Advance levels in order, select the supervisor from the recipient's team or branch, log each level durably, and prevent duplicate events under retries. Add an operator view for failed delivery, missing supervisor, stale jobs, and paused schedules. Define an explicit retry contract for each real outbound channel; inbox persistence alone does not prove email or SMS delivery.

**Exit check:** missing acknowledgement escalates once per configured level, acknowledging stops later levels, worker retries do not duplicate events, and an operator can identify and repair failures.

## Phase 4 — Calendar and SLA accuracy

Expand all occurrences inside a requested calendar window, enforce an upper bound, and use the organization's IANA time zone for local display and reporting. Define monthly behavior for dates such as the 31st and ambiguous or missing daylight-saving times. Show actual task SLA due dates and escalation states from stored records. Add filters for branch, team, owner, and status with scoped pagination.

**Exit check:** calendar, queue, and inbox agree around time-zone boundaries, transfers, holidays, and late task updates.

## Phase 5 — Release proof

Run migrations, queue workers, and scheduler in staging with a non-fixture organization. Verify role permissions, offboarding, worker crash recovery, idempotency, load, observability, and rollback. Record a real end-to-end workflow and the test and deployment evidence required by the implementation plan. Tier 4 is complete only when these checks and the earlier phase exit checks pass.

## Current limits

- The calendar currently shows each schedule's next run, not every recurrence in the window.
- The existing retry worker only restores failed **inbox** rows; no external notification channel has been integrated.
- Existing schedules created before the delivery migration have no recipient or next run and need an explicit migration or manager re-creation before they can run.
- Task SLA and CRM follow-up automation remain separate from reminder schedules.
