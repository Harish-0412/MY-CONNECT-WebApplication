# Tier 4 workflow automation: delivery plan

Tier 4 is **in progress**. The connected workspace uses persisted organization, employee, schedule, task, notification, and delivery records. The public Pages preview and Phase 0 fixture are separate demo paths and must not be used as release evidence.

## Phase 1 — Durable reminder delivery (implemented locally)

An authorized manager selects an active recipient from the scoped employee directory, enters notification content and a one-time, daily, weekly, or monthly schedule, and sets retry and optional escalation policies. The API stores the recipient and next run. A minute-based worker creates a real inbox notification and delivery log in one database transaction, advances the next run in the organization's configured time zone, and uses a unique occurrence key to prevent duplicate delivery. If the recipient is inactive or moved out of scope, delivery pauses. Cron is unavailable until its syntax, DST behavior, and execution semantics are implemented and tested.

The recurrence calculation uses the original start date in the organization's IANA time zone. A schedule on the 31st runs on the final day of a shorter month and returns to the 31st when available. At a missing DST wall time, it shifts to the first valid local time for that occurrence; later days return to the original wall time. The timezone is saved on each schedule so a later organization setting change does not silently shift it. The migration pauses older schedules with no recipient, and managers can repair them in the connected UI by selecting an active recipient and a new start.

**Verified locally:** due delivery and retry idempotency, scope denial, offboarding pause, month-end recurrence, spring and fall DST transitions, legacy backfill and repair. Run the same path with the deployed scheduler and queue worker before staging sign-off.

## Phase 2 — Work queues and assignment rules (implemented locally)

CRM leads and calling work now share the persisted `tasks` queue. Organization or branch policies specify due offsets, SLA offsets, optional inbox reminders, and manual or round-robin intake assignment. Branch rules override organization rules. Rules are changed through an audited manager UI. Saving the first lead policy queues an idempotent backfill of existing leads. Automatic intake, task reassignment, completion, and offboarding update current ownership and cancel obsolete reminders while preserving CRM assignment history. Staff can filter due and overdue work; supervisors can also filter by branch, team, owner, kind, and status. The workspace shows actual due and SLA timestamps and lets users set a new due time instead of a fixed reschedule interval.

**Verified locally:** round-robin allocation, policy deadlines, reminder idempotency, reassignment, completion, branch isolation, role denial, and audit entries. The organization lock and unique task keys serialize concurrent assignment and reminder creation; staging load and concurrency proof remains part of release sign-off.

## Phase 3 — Escalation and delivery operations (inbox monitoring implemented locally)

The connected **Delivery operations** view shows failed inbox notifications, late schedules, worker run history, and scoped recovery actions. Recovery requires an audit reason. A failed inbox item is queued for retry; a late schedule is delivered through its occurrence-safe worker path. Worker jobs record completion and exhausted failure timestamps, and inbox retry runs lock the notification to avoid duplicate attempts. Escalations continue to use stored rules and durable events.

Inbox is the only workflow delivery channel currently wired and approved. No email or SMS notification transport is claimed. Adding either requires an approved provider, consent and failure contract, delivery receipts, retry policy, and staging proof for that channel. The platform operator must inspect Laravel `failed_jobs` for a failed queue job and retry the specific job after diagnosing its error; the product UI never replays an unscoped cross-organization queue payload.

**Exit check:** missing acknowledgement escalates once per configured level, acknowledging stops later levels, worker retries do not duplicate events, and an operator can identify and repair failures.

## Phase 4 — Calendar and SLA accuracy (implemented locally)

The calendar expands every occurrence in a requested window of at most 62 days and 500 events, including historical delivered runs. Each event has a unique occurrence ID, its schedule time zone, and planned or delivered status from the inbox record. The UI lets staff navigate months and open the originating schedule. The Delivery operations view checks saved queue tasks against SLA deadlines, active task reminders against current ownership and completion, and delivered inbox items against their delivery logs. The work queue shows stored SLA timestamps and scoped filters.

**Exit check:** calendar, queue, and inbox agree around time-zone boundaries, transfers, holidays, and late task updates.

## Phase 5 — Release proof (runner implemented; staging execution pending)

The **Tier 4 staging proof** panel is available to a governance manager in Delivery operations. It refuses local or test environments and the Phase 0 fixture organization. In staging, it stores the result of live readiness, recent worker runs, actual schedule-to-inbox delivery, an SLA task reminder delivered to the inbox, assigned CRM work, calling work delivered to the inbox, saved assignment rules, and zero consistency issues. A blocked run is retained with each observed value; it is never presented as proof of completion.

To complete the staging run: deploy the migrations before starting the workers; configure a real organization and approved integration references; record the required routing and privacy decisions; save task rules; create and deliver a real schedule and a real CRM or calling task with an SLA and reminder; run readiness; then run the Tier 4 proof from the UI. Review worker failures, queue retries, offboarding, concurrent delivery, and rollback on the staging stack and retain the run IDs. This requires a reachable staging URL and operator access. The supplied GitHub repository URL is a source repository, not a staging deployment.

## Current limits

- The calendar expands a bounded window; it does not provide an unlimited historical export.
- The retry worker restores failed **inbox** rows; no external notification channel has been integrated or approved for workflow delivery.
- Older schedules with no recipient are paused automatically. A manager must set the recipient and a new start in the schedule detail before they run.
- Policies affect new tasks and rescheduled SLA calculations. Existing stored due dates are preserved until a user explicitly changes them. If no policy exists for an automatic calling task, it is due immediately and has no SLA rather than silently applying a fixed deadline.
- Staging proof is pending because this workstation has no Docker executable, staging URL, or deployment access. The GitHub repository page supplied during this task currently shows no deployed application. The API and web checks here run locally.
