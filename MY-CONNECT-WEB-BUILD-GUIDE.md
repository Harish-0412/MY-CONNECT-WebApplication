# MY CONNECT Web Application Build Guide

MY CONNECT gives a multi-branch telecalling organization one place to manage its workforce, customers, leads, calls, follow-ups, and performance. The web application serves administrators, team leaders, and employees. Customers interact with the organization through its business phone numbers.

This guide turns the supplied MY CONNECT brief into an implementation plan for two developers. **Core** items are required for the complete web product. **Recommended defaults** are practical choices for the first implementation. **Additional features** are proposed enhancements that can be scheduled independently after the core workflows work.

Use the [implementation plan](MY-CONNECT-IMPLEMENTATION-PLAN.md) for the reviewed Tier 1–3 backlog, developer ownership, and acceptance tests.

## Contents

- [1. Product scope](#1-product-scope)
- [2. Users and permissions](#2-users-and-permissions)
- [3. Website screens and navigation](#3-website-screens-and-navigation)
- [4. End-to-end workflows](#4-end-to-end-workflows)
- [5. Business rules and record lifecycles](#5-business-rules-and-record-lifecycles)
- [6. Services and architecture](#6-services-and-architecture)
- [7. Data model and API contracts](#7-data-model-and-api-contracts)
- [8. Reports and metrics](#8-reports-and-metrics)
- [9. Security and operational readiness](#9-security-and-operational-readiness)
- [10. Delivery plan for two developers](#10-delivery-plan-for-two-developers)
- [11. Acceptance and release checklist](#11-acceptance-and-release-checklist)
- [12. Additional services and features](#12-additional-services-and-features)
- [13. Decisions to confirm](#13-decisions-to-confirm)

## 1. Product scope

Build one web application with four workspaces and one backend. Keep customer profiles branch-scoped and use a private organization-wide phone index for matching. Maintain a scoped history of assignments, calls, outcomes, and tasks. The web application covers telecalling workforce operations, including branches, teams, employee onboarding, availability, and extensions. The employee mobile app is a separate deliverable and can use the same backend contracts.

The brief specifies **one active central telephony provider account**, **one public incoming number**, and **one public outgoing identity**. Each employee has an internal extension mapped to a callable endpoint. Every conversation has its own call session even when employees place calls using the same public identity. Start with provider-bridged click-to-call if the provider test succeeds. The browser initiates and monitors the call, and the employee speaks through the configured endpoint.

Use **10 branches, 50 teams, 500 employees, and 100,000+ customer records** as the brief's reference workload. Agree on separate targets for simultaneous calls, import sizes, and report volume before setting production capacity.

```mermaid
flowchart LR
    A[Import or create lead] --> B[Validate and link customer]
    B --> C[Assign lead to employee]
    C --> D[Place or receive call]
    D --> E[Record call status]
    E --> F[Save business outcome]
    F --> G{Follow-up needed?}
    G -->|Yes| H[Schedule callback or task]
    H --> D
    G -->|No| I[Continue, convert, or close lead]
    F --> J[Update customer history and reports]
    I --> J
```

## 2. Users and permissions

| Role | Responsibility | Data scope |
| --- | --- | --- |
| Super Admin | Manage organization structure, privileged access, provider settings, monitoring, and enterprise reporting. | Organization-wide, with permission checks for sensitive actions. |
| Branch Admin | Onboard employees, manage teams, import leads, distribute work, oversee calls, and review branch results. | Assigned branch. |
| Team Leader | Manage lead assignments, employee availability, workload, overdue work, and escalations. | Assigned teams and employees within them. |
| Employee | Call customers, record outcomes, complete follow-ups, and see personal activity. | Assigned leads, permitted customer context, personal work, and personal reports. |
| Customer | Call the business and receive calls and callbacks. | Uses the telephone channel. |

### Proposed permission matrix

| Action | Super Admin | Branch Admin | Team Leader | Employee |
| --- | --- | --- | --- | --- |
| Create branches and appoint Branch Admins | Yes | — | — | — |
| Configure provider, public numbers, and central routes | Yes | — | — | — |
| Manage departments, teams, employees, and extensions | Organization | Branch | View assigned teams | View own profile |
| Import spreadsheets and review import errors | Organization | Branch | — | — |
| Assign, reassign, or distribute leads | Organization | Branch | Assigned teams | — |
| View and update leads or follow-ups | Organization | Branch | Assigned teams | Assigned work |
| Place customer calls | Optional permission | Optional permission | Optional permission | Assigned work or permitted manual dialling |
| Monitor live calls | Organization | Branch | Assigned teams | Own calls |
| Play authorized recordings | Organization | Branch | — | — |
| View reports and export allowed data | Organization | Branch | Assigned teams | Own activity, with export separately granted |
| Manage security settings and view audit logs | Organization | Delegated branch capabilities | — | — |

The API checks both the action permission and the target record's scope through a shared access service across search, lists, details, nested history, real-time subscriptions, recordings, and exports. Use a minimal internal phone index keyed with an organization-scoped HMAC for dedupe and routing. Customer profiles, leads, and their activity are branch-scoped. Import feedback, search results, and links reveal only allowed records. Reassignment changes current ownership while immutable branch, team, and employee snapshots preserve historical attribution. Serialize call responses from explicit field allowlists. Employee and Team Leader payloads omit all recording fields, and playback uses a dedicated administrator endpoint.

## 3. Website screens and navigation

Routes are examples. Use the same page components where roles share a workflow and let access policies define which actions or records appear.

| Screen | Example route | What to ship |
| --- | --- | --- |
| Sign-in, invitation, and account recovery | `/sign-in`, `/activate`, `/reset-password` | Login, invitation acceptance, recovery, administrator management, session handling, and role-aware redirect. |
| Dashboard | `/dashboard` | Organization and branch KPIs, team activity and escalations, or the employee's work queue. Link each count to the matching filtered list. |
| Organization, branches, departments, and teams | `/organization`, `/branches`, `/teams` | Create and manage the organizational hierarchy, assign managers, and view membership. |
| Employees and extensions | `/employees`, `/employees/{id}` | Invite, edit roles and membership, assign extensions, configure endpoints, view availability, and deactivate employee accounts. |
| Customer directory and profile | `/customers`, `/customers/{id}` | Scoped search, contact and consent details, related leads, timeline, calls, follow-up history, and authorized recording links. |
| Leads and pipeline | `/leads`, `/leads/{id}` | Create, search, filter, and track leads. Show stage, owner, due follow-up, history, and permitted call and assignment actions. |
| Import center | `/imports`, `/imports/{id}` | Upload Excel or CSV, review validation, submit import, monitor progress, and download scoped row errors. |
| Assignment queue | `/assignments` | See unassigned leads, eligible employees, workloads, and assignment results. Support manual, bulk, and basic automated assignment. |
| Employee calling workspace | `/workspace` | Show today's work, assigned leads, customer context, click-to-call, permitted manual dialler, live state, and resumption of pending dispositions. |
| Live activity | `/operations/live` | Show current call state, employee availability, queues, and missed-call activity within the role's scope. |
| Call log and recording detail | `/calls`, `/calls/{id}` | Filter calls by status, direction, employee, and date. Show call history, duration, disposition, follow-up, and authorized playback. |
| Disposition form and pending list | `/calls/{id}/disposition`, `/dispositions/pending` | Capture an outcome and notes, require callback details where applicable, and recover unfinished required dispositions. |
| Tasks and follow-ups | `/tasks` | Show due, overdue, upcoming, and completed work. Complete, reschedule, assign, and escalate where permitted. |
| Missed calls and callback SLA | `/tasks/missed-calls` | Show due times, assigned owners, callback attempts, and escalations. Include calls recovered from the provider fallback. |
| Availability and routing schedules | `/settings/routing`, `/workspace/status` | Configure business hours, holidays, after-hours destinations and queues. Show available, on call, wrap-up, break, and offline states. |
| CRM configuration, campaigns, and sources | `/settings/crm`, `/campaigns` | Manage lead stages, disposition options, typed custom fields, campaigns, and lead-source attribution. |
| Contact preferences and privacy requests | `/settings/contact-policy`, `/privacy/requests` | Manage consent, preferences and DND/scrub evidence. Review and run authorized erasure or retention actions. |
| Usage and cost | `/reports/usage` | Show usage, costs, capacity, and balance or spend alerts within the role's scope. |
| Notifications | `/notifications` | Show assignments, reminders, missed-call work, and pending dispositions. Link each item to its underlying record. |
| Reports and exports | `/reports`, `/reports/exports` | Display scoped KPIs, trends, pipeline, and performance comparisons. Generate and retrieve scoped exports. |
| Telephony administration | `/settings/telephony` | Configure provider credentials indirectly through secret storage, map the two numbers, set inbound routing and fallbacks, and inspect integration health. |
| Security and audit | `/settings/access`, `/audit` | Manage permissions and sessions. Search permitted sensitive actions and recording-access events. |

Each list needs pagination or an equivalent bounded view, usable filters, and clear empty, loading, error, and unauthorized states. Distinguish a provider request in progress from a connected call. Show a refresh or reconnect path when call updates go stale. Make dial, save, and follow-up actions accessible by keyboard and label statuses with text as well as color.

## 4. End-to-end workflows

### 4.1 Organization setup and employee onboarding

1. The Super Admin creates the branch and invites its Branch Admin.
2. The Branch Admin configures departments and teams and invites the employee with the appropriate role and team membership.
3. The system assigns a globally unique extension and maps it to the employee's approved mobile number, SIP endpoint, or supported VoIP client.
4. The employee activates the account and signs in. Confirm the endpoint can receive a test call before marking it ready for live routing.
5. On offboarding, revoke sessions and protected real-time delivery, remove routing and assignment eligibility, and move open leads, tasks, and pending dispositions to authorized queues. Retire the extension permanently and preserve historical attribution.

### 4.2 Lead creation, import, and distribution

1. An authorized user creates a lead individually or uploads an Excel or CSV file. Offer a documented column template and show required fields.
2. Validate structure and size, normalize phone numbers, and flag invalid rows, duplicates within the file, and matches in authorized branch records. An internal match elsewhere leaves branch-visible import results unchanged.
3. Link accepted rows to customer identities and create leads using the agreed duplicate policy. A repeat enquiry can be a new lead for an existing customer.
4. Show import totals and a downloadable error report. Give each batch a durable ID so retrying interrupted work avoids creating duplicate records.
5. Make new leads available for assignment. Start with manual assignment and round-robin across eligible employees within the branch or team. Use transactions so two supervisors cannot inadvertently assign the same lead at the same time.
6. Notify the assigned employee. On reassignment, record previous and new owners, actor or rule, timestamp, and reason where required. Apply the agreed ownership policy to outstanding tasks.

### 4.3 Outbound calling

1. An employee opens an assigned lead and clicks **Call**. For permitted manual dialling, apply the same eligibility checks and link the session to an accessible customer or lead where possible.
2. The API verifies scope, endpoint, approved destination, purpose, consent and applicable DND/scrub evidence, and any required pending disposition. Enforce per-employee rate and daily limits, per-customer contact caps, branch and account concurrency, and a transactionally reserved employee, lead, and contact point. Store the session before asking the provider to connect the employee and customer. Permitted unlinked manual calls create or flag a scoped enquiry, with an auditable purpose.
3. The UI shows progress as provider events arrive. Store the provider identifiers and track call legs as needed to distinguish the employee endpoint from the customer endpoint.
4. When the call ends, store the result, duration, and recording status. Open the required disposition when applicable, even if the employee reconnects later.
5. If the provider rejects the request, expose a useful failure reason. If the request times out after possibly being accepted, reconcile provider state before creating another customer call.

### 4.4 Inbound calls, queues, and missed-call recovery

1. A caller dials the central incoming number. The provider passes the inbound call to the configured route. Authenticate the provider interaction using its supported mechanism.
2. Use a time-bounded routing endpoint and a fresh Redis lookup for eligible candidates. For one eligible branch with an active lead, try the assigned employee and then the branch queue. For matches across branches, use IVR branch selection by default. For unknown callers, use general intake or a selected branch. Configure a static provider-side fallback group or voicemail for timeouts, deployment outages, and cache failures.
3. Check employee availability. Route to an available alternate, allow transfers where configured, or queue the caller according to business hours, queue limits, and fallback rules.
4. When a call connects, attribute each employee leg using a snapshot and show only permitted customer context. For an identifiable unknown caller, create or reuse a branch enquiry lead for the answering employee. For unidentified or ambiguous numbers, create a review item. Store transfers as legs of the original conversation. The last employee who connects with the customer owns the disposition by default.
5. If the call ends without an answer, log the missed call and create one callback task with an SLA for the branch, employee, or intake queue. Reconcile provider fallback records and voicemail so missed calls during outages can be recovered.
6. Configure inbound handling on the outgoing public identity. Prefer the same routes and fallback as the main number. If inbound transfers are unavailable on that identity, prove the provider can play an announcement giving the main number. Validate either behavior before live traffic.

### 4.5 Post-call disposition and follow-up

1. Keep the provider result, such as **Answered**, separate from the employee's business outcome, such as **Interested, follow-up required**.
2. Pre-fill the disposition form with the call reference, customer, technical result, and duration. Show the applicable outcomes and require the fields defined for each outcome.
3. Save the disposition and applicable lead transition or follow-up task together. A repeated save should return the existing result instead of creating a second task.
4. Create required pending dispositions when a call is finalized under the outbound admission lock. Persist them across browser sessions and block the next outbound call at the backend until resolution. Offer one-tap outcomes for eligible failed or unanswered calls. Allow a scoped Team Leader to resolve exceptions with a recorded reason and audit entry.
5. Notify the owner when a follow-up is due. The owner can complete it, reschedule it, or place the linked callback. Team leaders can see overdue work and escalate it within their scope.

### 4.6 Recordings and playback

1. Play the announcement before the recorded conversation. Apply the approved recording eligibility, consent, and opt-out policy and skip recording when required conditions cannot be verified. Track whether each recording is pending, available, unavailable, or expired.
2. Fetch eligible recordings asynchronously when ready, verify storage in a private encrypted object, and then mark ready. Retry delayed retrieval and restrict or expire the provider copy under the approved policy.
3. Require an authorized Super Admin or Branch Admin to request playback from a dedicated endpoint and provide a reason. Recheck scope, write the access audit, and issue a short-lived URL. Apply approved retention, holds, and deletion.

### 4.7 Reporting and supervision

1. Supervisors open the role-scoped dashboard and filter by date, branch, team, employee, or call and lead outcome.
2. Drill into the matching calls, leads, and tasks. Use customer access and recording permissions on every drill-down.
3. Generate large exports in the background. Revalidate permissions at generation and download, expire temporary output, and log access. Make the report period and metric definitions visible.

## 5. Business rules and record lifecycles

| Record or rule | Recommended implementation |
| --- | --- |
| Customer and lead | A customer can have multiple leads. Maintain a normalized phone lookup and branch relationships. Define how to handle shared phone numbers, ambiguous matches, and repeat enquiries. |
| Lead status | `New → Assigned → Contacted → Interested / Follow-up → Converted / Closed`. Define allowed transitions and who can reopen a record. Keep stage history even when a later outcome changes the current stage. |
| Call lifecycle | Track `Requested`, `Ringing`, `Connected`, and terminal outcomes such as `Completed`, `Busy`, `No Answer`, `Failed`, or `Missed` where applicable. Define how provider states map to the business view and which connected calls count as answered. |
| Business disposition | Maintain a configurable outcome catalog. For each outcome, define whether notes or a follow-up date are required and whether saving moves the lead stage. Decide which call directions and technical outcomes require a disposition. |
| Tasks | Use states such as `Open`, `Completed`, and `Cancelled`. Derive due and overdue views from the due time. Keep rescheduling and reassignment history. |
| Availability | Combine an employee's declared availability with active call state and configured endpoint readiness. Ensure each branch has a fallback for unavailable employees. |
| Call and webhook retries | Persist authenticated asynchronous callbacks in a durable inbox before acknowledgement. Process idempotently and keep call state monotonic. Reconcile missing events or uncertain calls through provider call details before any retry could dial the customer again. |
| Workload and call limits | Configure assignment eligibility, active-call limits, allowed outbound contact windows, and any supervisor override as explicit policy. |
| Time | Store timestamps consistently and display schedules and reporting boundaries in the configured business time zone. |

## 6. Services and architecture

The brief proposes Next.js and TypeScript for the web frontend, Laravel for the application API, MySQL for durable records, and Redis for queues and caching. Keep the backend as a modular monolith for the initial product. Telephony, imports, recordings, and reporting have clear module boundaries and can share the same deployment and database.

```mermaid
flowchart LR
    W[Next.js web app] -->|Authenticated API| A[Laravel application]
    A --> D[(MySQL)]
    A --> Q[(Redis queues and cache)]
    Q --> B[Workers and scheduler]
    A -->|Call requests and routing| T[Telephony provider]
    T -->|Call and recording events| A
    B --> S[(Private object storage)]
    B --> M[Email delivery]
    A --> R[Real-time updates]
    R --> W
```

### Application services to implement

| Service | Responsibilities and output |
| --- | --- |
| Identity and access | Invitations, activation, login, recovery, sessions, scope checks, and revocation. |
| Organization and workforce | Branches, departments, teams, employee lifecycle, extension allocation, endpoint mapping, and availability. |
| Customer and lead management | Customer search, branch relationships, lead status and ownership, interaction history, and communication preferences. |
| Imports and distribution | Upload validation, phone normalization, duplicate checks, resumable jobs, row errors, manual assignments, and automated assignment. |
| Telephony and routing | Provider adapter, dial requests, inbound routes and IVR, queues, transfers, call sessions and legs, authenticated events, and reconciliation. |
| Recordings | Eligibility and metadata, retrieval, private storage, signed playback, retention, and access auditing. |
| Dispositions and task automation | Required-outcome checks, business outcome storage, lead transitions, missed-call tasks, reminders, and escalation. |
| Notifications and real-time updates | In-app activity, call state broadcasts, due-task reminders, and account email. Use scope-checked channels and reload authoritative state on reconnect. |
| Reporting and exports | Scoped metrics, aggregate jobs where needed, report filters, export files, and export expiration. |
| Audit and operations | Sensitive activity logs, queue and provider health, reconciliation tooling, alerts, backup, and recovery. |

### Infrastructure and external accounts to provision

| Dependency | Purpose and setup check |
| --- | --- |
| Cloud telephony provider account | Prove the exact two-number configuration, caller identity, permitted traffic, capacity, inbound routing, extension mapping, events, and recording. Exotel and Plivo are candidates in the brief. Provision non-production testing capability as available. |
| Web and API hosting | Deploy Next.js and Laravel with HTTPS, environment settings, health checks, and an authenticated API origin strategy. The brief proposes AWS and Docker. |
| MySQL database | Store operational records and history. Configure migrations, monitoring, backups, and recovery. |
| Redis, workers, and scheduler | Process imports, reminders, recordings, reports, and reconciliation. The brief proposes Laravel Queue and Horizon for job visibility. |
| Real-time service | Broadcast call, availability, and task changes to authorized users. Laravel Reverb is the brief's starting option. Provide API refresh after reconnect. |
| Private object storage | Store recordings and temporary import or export files with scoped access, expiration, encryption, and retention controls. The brief proposes AWS S3. |
| Transactional email | Deliver account invitations and password resets. Configure sender identity and delivery monitoring. In-app notifications cover day-to-day work. |
| Domains, secrets, and observability | Provide DNS, TLS, environment-scoped secrets, structured logs, dashboards, and alerts. Protect webhook endpoints and provider credentials. |
| Build and release tooling | Run lint, tests, and builds in CI, version database migrations, and maintain deployment and rollback steps. The brief proposes GitHub Actions and OpenAPI as starting choices. |

The browser authenticates to the MY CONNECT backend using a Sanctum stateful session, Secure and HttpOnly session cookies, and CSRF protection. Provider credentials, callback verification, call state changes, and recording authorization are handled server-side. Keep Firebase and mobile push delivery in the mobile integration scope. Domain events for assignments, reminders, callback tasks, and required dispositions can serve both web and mobile clients.

## 7. Data model and API contracts

### Core entities

| Domain | Records to model |
| --- | --- |
| Organization | `organizations`, `branches`, `departments`, `teams`, and team memberships |
| Identity | `users`, roles, permissions, user role assignments, invitations, and sessions |
| Workforce | `employees`, `extensions`, `employee_availability`, and endpoint configuration |
| CRM | `customers`, customer-to-branch relationships, contact and consent preferences, `leads`, `lead_assignments`, and `lead_status_history` |
| Telephony | `telephony_accounts`, `virtual_numbers`, routing configuration, `call_sessions`, `call_legs`, and `call_events` |
| Outcomes | `disposition_types`, `call_dispositions`, `follow_ups`, `tasks`, and `reminders` |
| File-backed work | `import_batches`, `import_errors`, `call_recordings`, and `report_exports` |
| Tracking | `notifications`, `audit_logs`, `recording_access_logs`, and reporting aggregates where needed |

Use foreign keys and ownership constraints. Put unique constraints on extensions, provider identifiers within their provider/account scope, and once-per-call records such as the final disposition or missed-call callback task where the workflow warrants it. Index assigned work queues, normalized phone lookups, call timestamps, and report filters. Soft-disable employees and preserve operational records needed for reporting and audit. Handle deletion and anonymization according to the agreed retention policy.

### API surface to agree on before parallel implementation

| Area | Example API contract |
| --- | --- |
| Identity | Session creation and revocation, current user with permissions and scope, activation, recovery |
| Organization | Branch, department, team, employee, membership, and extension management |
| CRM | Scoped customer search and timeline, lead creation, transitions, assignments, and reassignment history |
| Imports | Upload batch, review validation, commit import, check status, and retrieve row errors |
| Calls | Start a call with an idempotency key, get session state, list calls, and request recording access |
| Provider callbacks | Inbound routing requests, call status events, and recording readiness events |
| Dispositions and tasks | List pending dispositions, save outcome, list reminders, and complete or reschedule tasks |
| Reports and notifications | Query metrics, request exports, read scoped activity, and mark notifications read |

Document resource identifiers, filters, pagination, error codes, timestamps, and access rules in OpenAPI. Return actionable errors for duplicate imports, invalid lead transitions, unreachable endpoints, pending dispositions, and missing permissions. Keep provider events and user-facing domain status separate. Use authorized real-time events for updates, and an API read as the source of truth after a refresh.

## 8. Reports and metrics

| Metric | Definition for implementation |
| --- | --- |
| Call counts and answer rate | Count call sessions under the selected direction and report period. Answer rate is answered sessions divided by attempted sessions. Define the attempted set and exclude duplicate events and call legs from the count. |
| Lead conversions and conversion rate | Show converted leads and converted leads divided by leads in the selected cohort. Agree on cohort membership and how to treat leads converted after the cohort's reporting window. |
| Average talk time | Total connected customer talk duration divided by answered calls. Define how transfers affect duration. |
| Missed-call rate | Missed incoming call sessions divided by total incoming sessions. |
| Follow-up completion | Completed due follow-ups divided by all follow-ups due in the measured period. Show overdue totals separately. |
| Disposition completion | Submitted required dispositions divided by calls requiring dispositions. |
| First response time | Time between lead creation and the first qualifying response. Decide whether this uses the first attempt or first successful connection. |
| Productivity and lead ageing | Show calls, completed tasks, and conversions per defined working period. Report lead age from creation to the report's reference time, with agreed handling for closed leads. |

Support date, branch, department, team, employee, call direction, technical status, lead stage, and disposition filters where relevant. Display unavailable denominators explicitly. Use historical snapshots for calls and assignments, and generate hourly or daily report rollups where appropriate. Store timestamps in UTC and compute report days in the configured business time zone. Supply matching data for each dashboard drill-down and export.

## 9. Security and operational readiness

- **Authorization.** Generate role and target-scope tests from the protected route inventory. Include manual dialling, real-time channels, exports, and recording links. Require strong passwords for privileged accounts, maintain two separate Super Admins before pilot, and revoke session and real-time access when permissions are removed.
- **Data protection.** Use HTTPS and encryption for stored data and recordings. Restrict object storage and credentials, keep private files out of logs, and expire access links. Record actor, scope, action, target, and time in sensitive audit trails.
- **Recording and contact policy.** Validate eligible traffic, consent and DND checks, caller identity, and announcement policy before enabling live traffic. Define retention, legal holds, erasure across storage and provider copies, and backup expiry. See [India compliance and data lifecycle](MY-CONNECT-IMPLEMENTATION-PLAN.md#india-compliance-and-data-lifecycle) for sources and implementation requirements.
- **File safety.** Validate upload format, size, structure, and data. Treat spreadsheet cells as data. Use text-encoded export values and verify that formula-like CSV values remain inert in supported spreadsheet applications.
- **Operational consistency.** Use database transactions for assignments and required disposition saves. Handle provider retries, concurrent requests, worker restarts, delayed recordings, and expired exports. Apply rate limits to public and sensitive endpoints.
- **Monitoring and recovery.** Track call initiation failures, unprocessed events, stale calls, queue delay, import failures, recording errors, and unusual spikes in missed calls. Exercise backup restoration and document who responds to provider or worker outages.
- **Environment separation.** Maintain development, staging, and production configuration. Use synthetic customer data in development and staging. Keep production recordings, customer exports, and credentials in their approved environment.

## 10. Delivery plan for two developers

Use parallel feature ownership and a shared API contract. **Developer A** leads workspaces and access scope, CRM workflows, inbound routing, and dispositions. **Developer B** leads identity and infrastructure, imports and assignments, outbound calling, provider events, and recording operations. The [implementation plan](MY-CONNECT-IMPLEMENTATION-PLAN.md#team-split-and-handoffs) gives ticket-level ownership and review handoffs.

| Milestone | Developer A | Developer B | Shared exit condition |
| --- | --- | --- | --- |
| 0. Contracts and telephony proof | Start the web shell and two-branch test harness. | Start Laravel infrastructure, staging, CI, and the provider proof. | Agree on scope and API shapes. Record provider results and remaining dependencies. |
| 1. Identity and workforce | Build workspaces, access scope, organization and team management, and workforce screens. | Implement login, invitations, session/channel revocation, extensions, and lifecycle APIs. | An employee can activate an account and automated scope tests cover both branches. |
| 2. CRM and allocation | Build scoped customer and lead workflows, configuration, import review, and consent and privacy screens. | Implement private identity matching, spreadsheet processing, assignment, conflict handling, and history. | A mixed-quality import and assignment demo passes cross-branch privacy and concurrency checks. |
| 3. Real calls, outcomes, and recordings | Build inbound routing, operator call screens, missed-call SLA queue, and dispositions. | Build outbound limits, provider request and event handling, recordings, and reconciliation. | Verify real calls, outbound-number callbacks, provider fallback, required dispositions, callback tasks, and administrator playback. |
| 4. Expanded workflow automation | Expand work queues, supervisor escalations, and notifications. | Implement reminder schedules, escalations, and delivery monitoring. | Due, overdue, and escalated work remains consistent across retries. |
| 5. Reporting and operations | Build role-scoped reports, drill-downs, audit views, and export progress. | Implement metric queries, exports, event monitoring, retention, backups, and recovery. | Seeded KPI totals match the source records and exports obey the same scope rules. |
| 6. Pilot and production readiness | Run pilot user journeys and refine usability and accessibility. | Validate capacity, harden integration and deployment, and rehearse recovery. | Pass the acceptance checklist and confirm production use of the telephony configuration before expanding rollout. |

Keep each ticket tied to a role, action, permission, UI behavior, and acceptance condition. For a feature with both UI and API work, merge the tested end-to-end slice before marking it complete. Pilot one branch or team, review missed calls and exceptions, and then expand after the same flows work under the agreed workload.

## 11. Acceptance and release checklist

### Functional acceptance

- [ ] A Super Admin can create a branch and appoint its admin. The Branch Admin can onboard an employee and allocate a working extension.
- [ ] Each role lands in its workspace and can perform its agreed actions. Branch and team isolation hold in screens, direct API requests, searches, reports, exports, and recordings.
- [ ] A spreadsheet containing good, invalid, repeated, and existing records produces correct counts, row errors, and no unintended duplicates after retries.
- [ ] Manual and automated assignments select eligible employees. Reassignment preserves prior ownership and historical report attribution.
- [ ] Two employees can place simultaneous outbound calls under the configured shared identity. Each call has the correct customer, employee, session, duration, and terminal result. Capacity testing covers the agreed production volume.
- [ ] Known and unknown inbound callers reach the intended route. Busy, queued, transferred, after-hours, and missed cases follow the agreed fallback. Repeated missed-call events create one callback task.
- [ ] A required pending disposition survives a closed tab or lost connection. Another outbound call remains blocked until the disposition is saved. Follow-up creation succeeds once when a save is retried.
- [ ] Recordings appear after asynchronous retrieval, remain private, and produce an access log when played by an authorized user.
- [ ] Follow-up reminders, overdue work, scoped KPIs, and report exports match the underlying records and configured time zone.
- [ ] Offboarding revokes access, removes routing eligibility, and queues open work for reassignment while preserving history.

### Release readiness

- [ ] Validate the exact two-number configuration, intended traffic categories, provider concurrency, and callback behavior for the outgoing identity under the approved provider account.
- [ ] Exercise provider timeouts, repeated and out-of-order events, invalid callbacks, and worker restarts. Confirm call state reconciles and customer calls and tasks are created only as intended.
- [ ] Test agreed import, search, report, and concurrent call workloads. Record observed limits and operational thresholds.
- [ ] Approve contact, consent, recording, retention, and access policies. Verify protection of recordings, exports, credentials, and privileged accounts.
- [ ] Exercise backup restore and deployment rollback. Verify system health checks, operational alerts, and support ownership.
- [ ] Complete one pilot with representative users from each internal role and resolve release-blocking findings.

## 12. Additional services and features

These proposals expand the supplied brief in ways that fit the same telecalling workflow. Confirm each with pilot users before adding it to delivery commitments.

### Proposed additions beyond the brief

| Priority | Feature | User value and implementation |
| --- | --- | --- |
| Near-term | Saved import mappings | Let Branch Admins save a mapping for a recurring spreadsheet source so future uploads use the same columns and validation rules. Add it to the existing import workflow. |
| Near-term | Personal saved views | Let employees and team leaders save frequent lead and task filters, such as overdue callbacks or leads requiring a first response. Reuse existing scoped queries. |
| Near-term | Versioned call scripts and objection guides | Let authorized admins publish scripts by lead source or campaign. Show the current script while an employee calls and preserve which version was used where useful. |
| Near-term | Operations exception inbox | Give supervisors one place to resolve unclear customer matches, unassigned callbacks, failed imports, and calls waiting for reconciliation. Reuse the existing job and call states and route issues to the correct owner. |
| After pilot | Lead-source integrations | Accept leads from approved website forms or partner systems through authenticated integrations with source attribution, deduplication, and per-source mappings. |
| After pilot | Scheduled report delivery | Let authorized managers subscribe to a scoped report summary with a link that rechecks access. Reuse report jobs, permissions, and email. |
| After pilot | Training workspace | Give new employees a practice queue with synthetic customers and simulated call events before granting live calling access. |

### Advanced options already raised by the brief

| Feature group | What it would add | Dependency |
| --- | --- | --- |
| Workforce and routing optimization | Workload-, skill-, and priority-based assignment, intelligent callback timing, and expanded missed-call recovery rules. | Reliable availability, assignment history, and measured callback outcomes. |
| Conversation intelligence | Multilingual transcription, human-reviewed summaries, and suggested dispositions. | Approved processing of recordings and transcripts, retention rules, and review workflow. |
| Quality and sales intelligence | QA scoring, lead scoring, anomaly detection, natural-language analytics, and predictive conversion. | Stable metrics, sufficient historical data, and scoped access to outputs. |
| Browser softphone | WebRTC or SIP calling with in-browser audio. | Supported provider endpoints, browser and headset testing, and fallback behavior. |

## 13. Decisions to confirm

| Decision | Working assumption for planning | What needs confirmation |
| --- | --- | --- |
| Provider and two-number feasibility | One central account and two public numbers, starting with provider-bridged calls. | Demonstrate caller identity, concurrency, eligible traffic, inbound routes, outgoing-number callbacks, recordings, and endpoint behavior under a provisioned account. |
| Data access and ownership | Organization, branch, team, and personal scope as shown in the matrix. Recordings are administrator-only. | Approve multi-team membership, branch transfer rules, manual dial permission, cross-branch recording handling, exports, and privileged overrides. |
| Customer identity and lead duplication | Normalize phone numbers and keep customer and lead records distinct. | Decide when shared numbers need manual review, which imported duplicates to skip, and when a repeat enquiry creates a fresh lead. |
| Routing and availability | Known callers route by assigned employee or branch. Other calls use IVR or fallback. | Approve business hours, wait limits, caller handling when unavailable, queue ownership, and callback deadlines. |
| Outcome and escalation policy | Use a configurable outcome catalog and enforce required dispositions before another outbound call. | Approve the mandatory cases, required fields, status transitions, escalation timing, and supervisor resolution. |
| Recording and customer preferences | Record only eligible calls and serve recordings privately. | Approve notices, consent, contact preferences, retention, deletion, and playback/download rights. |
| Capacity and service targets | Use the example organization for planning and begin with a limited pilot. | Set peak simultaneous calls, daily calls and imports, expected data growth, response targets, recovery time, and allowable data loss. |
| KPI definitions | Start with the formulas in this guide. | Approve reporting time zone, conversion cohort, first response rules, productivity periods, and transfer attribution. |

Start with the provider proof and shared API contracts while building the identity and organization foundation. The first integrated demo should show a real lead progressing from import through call, disposition, callback, and a scoped report.
