# MY CONNECT Web Implementation Plan

This plan is for two developers building the complete MY CONNECT web application. It details **Tier 1, Foundation**, **Tier 2, CRM**, and **Tier 3, Telephony**. A short Phase 0 covers setup and provider verification. Tiers 4–7 map the remaining project so the team can finish the first three without creating avoidable rework.

Use this plan for sequencing and acceptance. Use the [web build guide](MY-CONNECT-WEB-BUILD-GUIDE.md) for product scope, users, and the screen inventory. Every checklist item describes work to build or verify.

## Contents

- [Delivery roadmap](#delivery-roadmap)
- [Team split and handoffs](#team-split-and-handoffs)
- [Phase 0. Setup and provider feasibility](#phase-0-setup-and-provider-feasibility)
- [Tier 1. Enterprise foundation](#tier-1-enterprise-foundation)
- [Tier 2. CRM and lead operations](#tier-2-crm-and-lead-operations)
- [Tier 3. Telephony and the first complete calling workflow](#tier-3-telephony-and-the-first-complete-calling-workflow)
- [India compliance and data lifecycle](#india-compliance-and-data-lifecycle)
- [Tiers 4–7. Remaining project](#tiers-47-remaining-project)
- [Completion evidence](#completion-evidence)

## Delivery roadmap

| Phase | Deliverable | Exit condition |
| --- | --- | --- |
| **0. Setup and feasibility** | Local and staging setup, API contracts, test fixture, and a provider proof on approved test endpoints. | Both developers can run the system. The provider proof records a pass, failure, or dependency for each mandatory capability. Foundation and CRM can proceed during provisioning. |
| **1. Foundation** | Four role workspaces, secure identity, workforce management, immutable extension assignment, scope enforcement, and audit. | Administrators can onboard staff in two test branches. Generated access tests and offboarding tests pass. |
| **2. CRM** | Scoped customers and leads, imports, assignment, configuration, campaigns and sources, contact preferences, and privacy request intake. | An authorized admin imports and assigns leads. Cross-branch, duplicate, export, and concurrency tests pass. |
| **3. Telephony** | Outbound and inbound calls, callback routing on both public numbers, recordings, missed-call work, durable dispositions, and shared-account controls. | A staged demonstration covers real calls and failure recovery. Live traffic requires the provider and policy gates below. |
| **4. Workflow automation** | Expanded task queues, notifications, escalation, calendar rules, and supervisor tools. | Teams can operate an entire day's work without manual spreadsheets. |
| **5. Reporting and cost** | Scoped operational reports, historical rollups, usage reconciliation, and exports. | Report totals reconcile against known records and provider usage. |
| **6. Production pilot and rollout** | Capacity testing, observability, recovery, retention jobs, privacy fulfilment, and branch rollout. | A representative branch passes operational, privacy, and security acceptance on the approved production configuration. |
| **7. Enhancements** | Improvements chosen from pilot evidence, such as saved views, import mappings, scripts, integrations, and optional browser calling. | Each enhancement has a defined owner, use case, and acceptance condition. |

## Team split and handoffs

Use a Laravel modular monolith with Next.js, MySQL, Redis, a worker and scheduler, private object storage, and an authorized real-time channel. Organize the backend around Access, Workforce, CRM, Telephony, and Reporting modules. Split by end-to-end feature so both teammates deliver UI, API, and tests within their areas. Each ticket has one primary owner and the other member reviews it.

| Workstream | Developer A | Developer B |
| --- | --- | --- |
| Shared setup | Web shell, accessibility conventions, typed API client, and browser test harness. | Laravel, database, Redis, workers, local containers, staging, CI, and provider evaluation. |
| Tier 1 | Access scope, authorization fixtures, role workspaces, branch/team screens and APIs, workforce screens. | Sanctum, invitations, MFA, employee lifecycle APIs, extension allocation, offboarding, audit storage, and session/channel revocation. |
| Tier 2 | Customer and lead workflows, pipeline/configuration, source/campaign tracking, consent and privacy request screens and APIs. | Private identity lookup, spreadsheet processing, dedupe, export hardening, assignment engine, concurrency, and assignment history. |
| Tier 3 | Inbound routing and provider fallback configuration, schedules and availability, missed-call queue, disposition workflow, operational dashboards. | Provider adapter, outbound admission and cost limits, event inbox and reconciliation, recording processing and playback authorization, usage collection. |
| Verification | Own joint demo scripts and the browser journey across roles, plus inbound failure tests. | Own the worker, API, concurrency, provider, and outbound failure test suites. Each developer tests their own feature before handoff. |

**Three shared contracts.** Agree on scoped API resources and error codes in Phase 0. Before Tier 2, agree on customer identifiers, lead versions, and membership snapshots. Before Tier 3, agree on normalized call events, when a call becomes final, disposition creation, and the transaction that blocks subsequent outbound calls. Keep these contracts in OpenAPI and checked-in sanitized fixtures. A can build against the fake provider while B completes real-provider integration.

**Handoff rule.** The owner ships the migration, API, web behavior, and tests relevant to the ticket. The reviewer exercises a permitted path and a denied or failed path. Merge small vertical slices into staging and demo one real workflow at each tier. Share the demo notes, test output, and open decisions in the project repository.

## Phase 0. Setup and provider feasibility

### Build setup

| Order | Owner | Work | Evidence |
| --- | --- | --- | --- |
| P0-01 | B | Bootstrap the Laravel app, MySQL, Redis, workers, scheduler, local object storage, and staging. Set up secrets, CI lint/tests/build, and reproducible database seeding. | A fresh checkout starts successfully and CI produces a staging build. |
| P0-02 | A | Bootstrap Next.js, navigation, reusable forms and tables, typed API client, and browser automation. Agree with B on service paths and session cookie behavior. | Four role shells render using the shared test fixture and can switch to authenticated API responses. |
| P0-03 | A + B | Seed two branches, teams within each, two Super Admins, Branch Admins, Team Leaders, and employees. Include the same customer phone in both branches and fixtures for an unknown caller and an offboarded employee. | Both teammates reproduce identical access and routing scenarios. |
| P0-04 | B with A | Open the provider capability checklist, gather approved test endpoints, and run the live proof. A records routing and user-facing outcomes. | Saved results for each provider check and a plan for any failed capability. |

### Provider proof and launch decisions

Run the following on a provisioned provider account using team-controlled test numbers and approved traffic. Confirm plans, credentials, and policies before connecting live customer data.

1. **Two public numbers.** An inbound call reaches the main route. A real outbound call displays the approved outgoing identity and can be called back. Prefer an inbound flow on the outgoing number that enters the same routing logic. If inbound transfer on that identity is unavailable, require the provider to demonstrate a short announcement that gives the main incoming number. If both behaviors are unavailable, change the provider or approved number configuration before enabling that traffic.
2. **Outage fallback.** Put a static fallback group or voicemail in the provider's own call flow for webhook errors or timeouts. Repeat the test with the app stopped and with the callback endpoint slow. Confirm fallback records or voicemail can be recovered for follow-up. Ensure the outgoing number's callback handling also works during an app outage.
3. **Capacity and endpoints.** Ring two different employee endpoints from overlapping calls. Confirm how the provider counts concurrent sessions and legs, which internal extension mapping works, and how timeout and transfer events are reported. Plan inbound headroom and safe outbound admission using these results.
4. **Provider event and recovery contract.** Capture sanitized example payloads for initiated, ringing, answered, terminal, missed, transferred, and recording-ready events. Verify callback authentication, external identifiers, replay handling, and whether the provider can find a timed-out call by request ID or another supported correlation key. Confirm the call-detail API can recover missing statuses and durations.
5. **Recording and cost.** Test notice playback before the recorded conversation, missing-notice and opt-out behavior, recording retrieval, provider-side access or deletion controls, billing records, and balance or spend alerts. Record where provider controls differ from the proposed design.
6. **Allowed traffic.** Document approved communication categories, eligible caller identity and number series, required registration and consent or preference-check mechanism, and any permitted calling windows. Get the applicable configuration confirmed with the provider and the organization's accountable owner.

Publish `pass`, `failed`, or `waiting on provider` for each result. Build Tier 1 and Tier 2 and run the fake provider while provisioning is pending. Mark Tier 3 complete on staging only when required real-provider tests pass. Production customer traffic stays gated by the applicable registration, policy, and production-readiness checks.

### Decisions to record before the dependent work starts

| Needed by | Decision | Owner for getting it resolved |
| --- | --- | --- |
| Tier 1 | Approve permission matrix, test fixture, deployment domains, and how server-side real-time revocation is enforced. | A owns the matrix and B owns the deployment/revocation proof. |
| Tier 2 | Agree on repeat enquiries, same-branch shared-phone handling, editable catalog scope, and who reviews privacy requests. | A drafts the product rules and B validates the constraints and import results. |
| Tier 3 admission | Set approved traffic categories, destinations, screening freshness, contact windows, per-employee and per-customer caps, and branch quotas with inbound capacity reserved. | B confirms provider constraints and records the values approved by the organization. |
| Tier 3 routing | Set schedules, IVR ambiguity handling, callback SLA, queue ownership, provider fallback, and disposition ownership after transfers. | A documents and tests the approved operating rules with the organization. |
| Before live traffic | Approve notice wording, recording eligibility and retention, erasure and holds, export rights, and any two-person approval for sensitive changes. | A owns workflows and evidence. B owns technical enforcement and provider verification. |

## Tier 1. Enterprise foundation

**Outcome.** All four roles can sign in and use their scoped workspaces. Organization structure and employees can be managed with reliable authorization and lifecycle controls.

### Implementation order and ownership

| Ticket | Owner | Implement | Handoff or acceptance |
| --- | --- | --- | --- |
| T1-01 Identity | B | Sanctum stateful SPA auth, invitations, password reset, session rotation, logout, and MFA for privileged administrators. Serve the browser and API through a same-origin gateway or same-site configured domains. Use a Secure, HttpOnly session cookie and the separate CSRF token flow. | A integrates `/me`, invitation, login, MFA, and recovery states. Verify CSRF and revoked sessions in staging. [Laravel Sanctum documentation](https://laravel.com/docs/13.x/sanctum) |
| T1-02 Access scope | A | One request-level access scope service for organization, branch, team, and own-work membership. Combine it with action policies and scoped queries. Reuse it for nested details, reports, export jobs, and real-time channel authorization. | B integrates the scope contract with session and channel revocation. Generate role and target-scope cases from the route inventory. |
| T1-03 Organization and workspace | A | Organization/branch/department/team CRUD, membership administration, role navigation, and dashboard shells. Branch Admin appointment stays organization-scoped. | Each role sees the correct workspace. API access tests also exercise direct requests that bypass navigation. |
| T1-04 Employee lifecycle | B for API, A for UI | Employee invitation, team membership, role assignment, encrypted endpoint storage, globally unique extensions, and active status. Separate employee identity from dated membership. Retire extensions permanently and preserve prior assignments. | Branch Admin onboards, edits, moves, and deactivates a test employee. The employee's old extension remains reserved. |
| T1-05 Revocation and history | B | Deactivation and scope changes update a session/access version and revoke affected sessions. Make real-time disconnect or immediate delivery revocation enforceable on the server. Publish an offboarding event to remove routing eligibility and queue work reassignment. | Test an already-connected browser losing protected API and channel access. Tiers 2 and 3 add consumers for leads, tasks, dispositions, and routing. |
| T1-06 Privileged controls | B for policy and audit, A for UI | Bootstrap two separate Super Admin accounts before pilot, enforce administrator MFA, capture actor/action/target/scope/time and required reasons, and record privileged changes. Protect against unintentionally losing the last active Super Admin. | Test MFA, audit visibility, and administrator recovery. Decide whether provider credential changes and bulk exports require a second approver. |

### Data, response, and test contracts

- Start with stable `organization_id`, `branch_id`, `team_id`, `employee_id`, and user identifiers. Record effective dates for memberships. Reserve immutable branch, team, and employee snapshots for assignment and call records. Concurrent workforce updates and call admissions need a defined effective ordering.
- Use public and privileged API resource serializers with explicit field allowlists. Employee and Team Leader call responses exclude recording fields, identifiers, playback links, and recording-existence hints. The separate administrator playback endpoint lands in Tier 3. The web UI uses the returned permissions for navigation and the API enforces them for every request.
- Generate tests over the route inventory with an explicit role/action/scope expectation for every protected route. Cover allowed records, same-branch other-team records, other-branch records, own records, inactive users, and an unauthenticated session. Cover JSON, collections, nested data, generated files, and WebSocket delivery as those features land. CI flags protected endpoints without a declared expectation.
- Store timestamps in UTC. Configure an IANA business time zone at the organization level and derive local-day boundaries for reporting, holidays, schedules, and contact caps. Pass stable codes for validation and conflict errors so the UI can display plain explanations.

### Tier 1 exit checks

- [ ] CI and staging deploy from a clean checkout. Both teammates can reset the two-branch fixture.
- [ ] Each of the four roles completes sign-in and sees its allowed workspace. Administrator MFA and invitation expiry are tested.
- [ ] Branch and team boundaries hold on lists, direct access, nested records, and available private channels. The generated policy suite runs in CI.
- [ ] Removing access stops an existing session and protected real-time delivery. A new employee receives a fresh extension after a prior employee is deactivated.
- [ ] Two distinct Super Admin accounts exist in the pilot configuration, recovery is documented, and privileged changes produce scoped audit entries.

## Tier 2. CRM and lead operations

**Outcome.** Branches can safely import, create, assign, and track leads. Customers can appear across branches without revealing those branches or their records. Calling policy has durable inputs before outbound calling is enabled.

### Implementation order and ownership

| Ticket | Owner | Implement | Handoff or acceptance |
| --- | --- | --- | --- |
| T2-01 Two-layer customer model | B for private identity, A for branch CRM | Normalize numbers with an explicit country context. Key a minimal internal phone index using an organization-scoped keyed HMAC with a managed secret, key version, and rotation plan. Keep callable numbers encrypted in branch contact records and restrict access to designated services. Treat a shared phone as a contact point that may map to more than one person. | A builds scoped directory, profile, lead details, and timeline. The index is internal and independent of branch response payloads. |
| T2-02 Configuration and attribution | A | Admin-editable lead stages, disposition catalog, typed custom fields, campaigns, and lead sources. Validate transitions, required fields, and allowed values. Archive settings or version them so old records and reports remain interpretable. Scope who can edit defaults and who can edit branch settings. | A lead keeps its source and historical stage meaning after a setting changes. B uses the catalog contract during imports. |
| T2-03 Upload and import | B | Validate file format, size, structure, required headers, row bounds, and fields. Accept CSV and XLSX in private staging. Treat spreadsheet cells as data and reject formula cells in imported data. Queue parsing, preview row results, commit idempotently, and expire temporary files. | Build a fixture with invalid rows, duplicate rows, repeat enquiries, and identical numbers in different branches. Retry the batch and compare counts. |
| T2-04 Import review and export experience | A for UI, B for file generation | Ship upload, preview, progress, row error download, and final counts. Scope downloadable files and neutralize formula interpretation in spreadsheet exports. Prefer explicit text cells for untrusted XLSX values. Test CSV compatibility with supported spreadsheet apps. | Exported text stays inert. A branch gets useful errors for its own file and no cross-branch match signal. |
| T2-05 Assignment and movement | B for engine, A for UI | Manual, bulk, and round-robin assignment against scoped eligibility. Use a transaction and a lead version check so concurrent stale edits receive a conflict. Snapshot branch, team, employee, actor, rule, and event time on each assignment. Reassign open work after offboarding. | Two supervisors try to update the same lead. One receives a conflict and reloads the winning result. Reports retain original attribution. |
| T2-06 Contact and privacy screens | A for workflows, B for policy data and jobs | Capture contact preferences by channel and purpose, opt-outs and DND/scrub decisions with source and freshness, and auditable privacy request intake. Include verified request state, authorized review, suppression, and deletion/hold decisions. Plan fulfilment through recordings and provider copies before live release. | Test opt-out, withdrawal, restricted evidence visibility, and a synthetic erasure request. The policy data is available to Tier 3 call admission. |

### Dedupe, assignment, and privacy rules

The import handoff defines branch-local contact decisions, batch retry behavior, catalog scope, and validation for preview and commit. [CRM import rules](docs/crm-import-rules.md)

1. **Keep import behavior branch-local.** Detect duplicates inside the submitted file and within accessible branch records with the agreed rules. A global index hit only links an internal identity. Give the same result and status for a valid new branch record regardless of a match elsewhere. Compare error text, status, preview and export contents, and identifiers across both cases. Flag same-branch shared numbers for review when the match is ambiguous.
2. **Commit ownership once.** Lock the lead during an assignment mutation, compare the supplied version, and commit the current owner and assignment history together. Use a repeatable idempotency key for a submitted batch. Pass a conflict result to the UI with a re-open path. Round-robin advances its position consistently with committed assignments.
3. **Preserve history on transfer.** Save explicit branch, team, and employee IDs at assignment time. Keep prior assignments immutable. A move changes future ownership and access. The authorized cross-branch transfer workflow rechecks scopes and applies open-task reassignment, while historical reporting can still attribute work using its snapshot.
4. **Separate preferences from eligibility.** Keep the caller's preferences, consent evidence, purpose, freshness, and the provider-approved screening decision distinct. Tier 3 calls a single eligibility interface at dial time so a withdrawal after import can still stop an applicable call. Give employees a scoped, generic blocked reason where a detailed reason could expose another branch.

### Tier 2 exit checks

- [ ] Each branch can independently create a local lead for the same normalized phone. Its UI, API, errors, exports, and search reveal only permitted branch records.
- [ ] A mixed-quality file produces the expected accepted and rejected rows. Replaying a batch or worker job leaves the lead count unchanged.
- [ ] Test exports contain inert text for formula-like values, separators, quotes, and control characters in the supported spreadsheet applications.
- [ ] Manual and round-robin assignment use eligible employees. Concurrent edits produce one committed assignment per version. Historical attribution survives branch/team changes.
- [ ] An admin can edit stages, outcomes, custom fields, and lead sources while old records keep their meaning.
- [ ] Consent, DND/scrub evidence, and a test privacy request can be administered by authorized staff. Offboarding hands unassigned work to the appropriate queue.

## Tier 3. Telephony and the first complete calling workflow

**Outcome.** The web application can place and receive approved provider calls, recover from missed or delayed events, prevent repeated or abusive dialling, capture dispositions, and serve recordings privately. Deliver the minimum callback and disposition workflows in this tier because reliable calling depends on them.

### Implementation order and ownership

| Slice | Developer A | Developer B | End-to-end result |
| --- | --- | --- | --- |
| T3-01 Call objects and events | Build dialler and call status UI against fake events. Define the disposition contract with B. | Build provider adapter, call session/leg tables, raw event inbox, event processor, and reconciliation. | A synthetic call moves from request to final state once, even with duplicate or out-of-order events. |
| T3-02 Outbound and outcome | Build call workspace, required disposition, one-tap terminal outcomes, Team Leader resolution, and callback task UI. | Build transactional call admission, consent checks, destination allowlist, rate and concurrency quotas, call reservations, and provider requests. Commit terminal state and the required disposition under the admission contract. | Real click-to-call works. A second call attempt is blocked while the employee has an active or unresolved call, a required disposition, or a policy restriction. |
| T3-03 Inbound routing | Build the routing service and route editor, business hours, holidays, availability, branch selection, callback SLA queue, and provider-side fallback configuration with B. | Expose the verified synchronous provider adapter, capacity and status interface, and event recovery. Capture provider call and transfer events. | Both numbers have tested inbound behavior. App or Redis downtime leads to the provider fallback and recoverable follow-up. |
| T3-04 Recording, usage, and sign-off | Build admin playback, live activity, quota/usage views, and the combined staging demo. | Build encrypted recording ingestion, authorized playback, provider usage and balance monitoring, and cost attribution. | Admin playback is audited. Call details for other roles contain zero recording data. Usage is visible by branch and account. |

### Call records and state

| Record | What to keep |
| --- | --- |
| `call_sessions` | Direction, provider correlation, purpose, scoped lead/customer link, intake or initiating branch, initiating employee/team snapshots where applicable, normalized state, timestamps, and terminal cause. One row per conversation. |
| `call_legs` | Provider leg ID, endpoint and role, connected timestamps, handling branch/team/employee snapshots, transfer order, and disposition ownership candidates. A separate leg records each endpoint or transfer attempt. |
| `provider_event_inbox` | Authenticated original payload, provider/account key, event ID or stable duplicate key, receipt and occurrence times, processing status, and attempts. Restrict access, encrypt sensitive data, and expire raw data per policy. |
| `call_admissions` and counters | Idempotency key, employee and lead reservations, organization/branch capacity, contact-point lock, daily attempt counters, and outstanding provider request correlation. |
| `call_dispositions` and `tasks` | Required/pending state, accountable employee snapshot, resolver and reason, outcome catalog version, and follow-up links. Use unique keys for once-per-call outcomes and missed-call tasks. |
| `call_recordings` and access audit | Provider recording reference, notice/eligibility state, encrypted object reference, fetch status, expiry or hold, and access actor/reason. |

Cache views and presence as needed. Durable records determine call state and release decisions. For transfer reporting, attribute the originating conversation to its owning branch once and attribute employee participation through legs. Base connected duration on the customer connection timeline so overlapping legs do not inflate totals.

### T3 outbound admission, dispositions, and abuse controls

1. Validate the employee and scope, endpoint, lead or approved manual destination, call purpose, contact hours, DND/scrub outcome and freshness where applicable, local and organization-level suppression, and per-customer contact policy. Use an allowlist of approved domestic dial patterns and block premium and international destinations by default. Disable manual dialling until explicitly granted. Authorized unlinked manual calls resolve to an existing scoped lead, create an approved branch lead, or enter a traceable review queue with a recorded purpose.
2. In a transaction, claim the request idempotency key and verify no active or unresolved call and no required pending disposition for the employee. Reserve the employee, lead, normalized contact point, and branch/account capacity. Enforce per-employee rate and daily limits and an organization-wide daily contact cap across branches. Use a generic denial where the cause could reveal another branch. Derive daily windows in the configured time zone and count provider-accepted attempts conservatively while a request is uncertain.
3. Commit the reservation and dispatch the provider request through durable work. Count capacity according to the verified provider model, including legs if metered that way. Reserve agreed headroom for inbound traffic. Handle quota exhaustion without consuming the remaining shared budget. If the provider response is uncertain, keep the reservation until reconciliation establishes the result. Use provider-supported idempotency or guarded manual resolution before any retry that could dial the customer again.
4. Normalize status from `Requested` through `Ringing` or `Connected` to a terminal outcome. Record business outcomes separately. Under the same employee admission guard, finalize a call, create its required pending disposition once, and release appropriate call reservations. This closes the gap between a provider ending a call and the disposition becoming enforceable. Late events can fill missing duration or recordings while the call stays final.
5. For eligible no-answer, busy, or failed calls, preselect the technical outcome and allow one-tap confirmation and a retry task where policy calls for it. Answered calls use the configured business outcome form. A Team Leader may resolve a team member's pending disposition with an explicit permission, reason, and audit entry. Append corrections and retain the original attribution. After transfer, the last employee who connected with the customer owns the disposition by default. Keep outbound admission blocked for the initiating employee while their call is active and require a disposition only from the accountable employee. If that employee leaves, move the item to the scoped supervisor queue for resolution.

### T3 inbound routing and missed calls

1. Use a small authenticated synchronous route handler with a measured deadline shorter than the provider timeout. Read a bounded Redis routing snapshot with eligible candidates, schedule version, and availability freshness. Invalidate on ownership, schedule, or employee status changes. For stale, ambiguous, or unavailable routing data, return an approved queue route or trigger the provider's static fallback. The provider owns the timeout path independently of the app, database, and Redis.
2. During business hours, route a known caller with one eligible branch and an active lead to its available owner, then branch queue. If multiple branches have eligible active leads, use IVR branch selection by default. If there is no clear match, route to general intake. Compare candidates privately. Caller ID helps routing, while user authorization governs what appears in CRM.
3. Support `Available`, `On call`, `Wrap-up`, `Break`, and `Offline`. Combine provider call status, employee status, and freshness checks. With stale presence, use the queue. Apply business hours, holidays, queue wait limits, and after-hours voicemail or routing policy. On the outgoing number, prefer the same routing. Use the tested announcement fallback when the provider can only announce the main number.
4. When an identifiable unknown caller connects, create or reuse a branch-scoped enquiry lead for the answering employee, tagged with the inbound source. Deduplicate by call session and the agreed open-enquiry policy. For withheld or ambiguous numbers, create an intake item for review. An inbound call creates no outbound marketing consent.
5. Create one callback task for each eligible missed inbound session, assigned to the selected branch or general intake when ownership is unknown. Track SLA due time, attempts, assignee, status, and escalation. After an outage, reconcile provider fallback logs or voicemail with internal sessions. Callbacks use the same outbound guard and contact policy as regular calls.

### T3 event reliability and recordings

1. Authenticate asynchronous provider callbacks and write the original event to the durable inbox before returning success. Process accepted events asynchronously with idempotent handlers. Retain separate receipt time and provider occurrence time. Allow safe reprocessing after a worker fails, and quarantine invalid or unmapped events for operational review.
2. Use a monotonic lifecycle projection. An older `Ringing` event cannot reopen a terminal call. Apply valid late facts independently of state progression, and derive customer connection from customer legs. Poll the provider for stale non-final sessions and requests with uncertain results. Reconcile fallback calls, finalize recovered records, and alert on sessions whose status the provider cannot verify.
3. Record only eligible calls under the approved policy. Play the customer announcement before the recorded conversation for both directions. Where consent or an opt-out applies, enforce it independently of the announcement. Skip recording when notice delivery, required consent, or provider recording control cannot be confirmed. Capture the policy version and evidence needed to explain eligibility.
4. On recording-ready events, enqueue a retryable fetch, verify the object, upload into private encrypted S3 storage, and mark ready only after successful storage. Restrict access to the provider copy and delete or expire it according to the approved policy and provider capability. Track copies that still require action.
5. Serve playback through a dedicated administrator endpoint. Recheck role and call scope, require a reason, persist an audit entry, then issue short-lived access to the private object. Team Leaders and employees receive no playback rights or recording metadata under the reviewed baseline. Cross-branch transfer recordings require a policy for mixed-branch audio. Default those recordings to Super Admin access until a narrower approved rule is implemented.
6. Report reserved versus used capacity, attempts, billed duration and cost where the provider supplies it, remaining balance or spend, and provider health. Keep branch allocations based on call-time snapshots. Label estimated cost and reconcile with billable provider records. Trigger alerts for low balance, high utilization, failed webhook processing, stale calls, missed fallback traffic, and recording failures.

### Tier 3 exit checks

- [ ] Two real overlapping outbound calls show the approved outgoing identity, with independent customer and employee attribution. The same customer and the same lead cannot be dialled concurrently by two employees.
- [ ] Blocked destinations, disallowed or stale policy decisions, employee rate limits, customer contact caps, and branch capacity are enforced through both lead and manual dial flows. Existing inbound capacity remains available.
- [ ] Both public numbers have the approved inbound behavior. The tested provider fallback responds when the routing app is stopped, Redis is unavailable, or the request exceeds its deadline.
- [ ] A known shared number routes via branch selection when ambiguous. An answered unknown caller creates one correctly scoped lead, and missed calls create one callback each with an SLA.
- [ ] Duplicate and late callbacks, a missing terminal event, an uncertain dispatch, a worker retry, and a transfer produce the expected final session, legs, attribution, and disposition owner. No retry dials a customer twice.
- [ ] A required pending disposition survives closing the browser. A simultaneous next-call attempt is blocked by the backend. One-tap outcomes, Team Leader resolution, and offboarding handoff are audited and leave follow-ups consistent.
- [ ] An eligible recorded call has the expected notice, private object, and authorized administrator playback. Denied responses, nested details, web events, and exports reveal no recording metadata to an employee or Team Leader. Access reason and expiry are verified.
- [ ] Staging demo goes from imported lead to real call, outcome, callback, scoped history, and branch usage. Keep the real-provider test evidence and the approved policy decisions with the release checklist.

## India compliance and data lifecycle

Sources reviewed on **7 December 2026**. The provider and the organization's accountable owner supply the approved configuration for production use.

| Topic | What the plan requires |
| --- | --- |
| Commercial calls, consent, and DND | Classify intended traffic and verify the latest applicable TRAI rules, DoT number allocation and directions, and the chosen carrier's registration and scrubbing workflow. Separate local opt-outs from provider/DLT evidence. Check the applicable preferences and consent at admission with category and validity considered. Block affected commercial traffic if the required check is missing or expired. Enable only categories proven compatible with the two-number setup. [TRAI consolidated regulations, November 2026](https://www.trai.gov.in/sites/default/files/2026-11/CR_10112026.pdf) · [TRAI amendment register](https://trai.gov.in/release-publication/regulations/amendments-page/7617) |
| Recording notice and eligibility | Adopt a pre-recording announcement as a product policy. Define eligibility by purpose, applicable legal basis, sector and provider rules, notice delivery, consent where required, and opt-out. Get wording and evidence requirements approved before activation. |
| Correction and erasure | Section 12 of the DPDP Act covers correction and erasure and includes retention exceptions. The published commencement notice schedules sections 11–17 for 18 months after its November 2025 publication, in May 2027. Build intake and fulfilment ahead of that scheduled date. Recheck applicable rules, amendments, and sector obligations before live use. [DPDP Act, section 12](https://www.meity.gov.in/static/uploads/2024/02/Digital-Personal-Data-Protection-Act-2023.pdf) · [Gazette commencement notice](https://www.meity.gov.in/static/uploads/2025/11/c56ceae6c383460ca69577428d36828b.pdf#page=2) |
| Erasure execution | Verify the requester and scope, decide lawful holds and suppression with the accountable owner, then erase or irreversibly anonymize eligible CRM fields, recordings, caches, exports, and provider copies. Preserve legally required records under restricted access and retain only minimal lawful audit evidence. A keyed hash can still be personal data. Define backup expiry and ensure restores reapply outstanding deletions before data returns to service. |
| Retention and storage estimate | At 500 employees × 80 dials × 40% connected × 3 minutes × 0.5 MB/minute, the illustration is about 24 GB per operating day. That is about 6.24 TB at 260 days or 8.76 TB at 365 days, before inbound recordings, replicas, or backups. Use measured recording sizes and approved retention by category for budgeting. Apply object lifecycle, hold, and deletion rules. |
| Spreadsheet safety | Use private uploads, type and structure validation, size and row limits, and formula rejection for imported data fields. Encode exported values as text in XLSX. For CSV, use a proper writer and neutralize formula-prone, control-character, and locale variants in final cells, including `=`, `+`, `-`, and `@`. Verify supported spreadsheet applications and document interchange trade-offs. [OWASP CSV injection guidance](https://owasp.org/www-community/attacks/CSV_Injection) |

## Tiers 4–7. Remaining project

Begin detailed Tier 4 work after the Tier 3 exit checks. Keep the validated call, identity, and event contracts in place as later features expand.

| Tier | Developer A | Developer B | Delivery evidence |
| --- | --- | --- | --- |
| 4. Workflow automation | Expand follow-up lists, notification inbox, calendar and SLA views, supervisor escalations, and branch overrides. | Implement reminder schedules, retry policies, assignment rules, durable escalation events, and delivery monitoring. | Due, overdue, completed, reassigned, and escalated work stays consistent through worker retries and time zone boundaries. |
| 5. Reporting and cost | Deliver branch, team, employee, campaign, and source dashboards with drill-down and scoped export requests. | Build daily rollups and hourly rollups where needed from immutable snapshots. Rebuild affected buckets after late corrections. Reconcile usage and billing. | Call, conversion, follow-up, and cost totals match underlying data, exports, and agreed reporting periods after transfers and employee moves. |
| 6. Production pilot and rollout | Run role-based user acceptance, accessibility checks, consent and privacy operation walkthroughs, and adoption feedback. | Test capacity and budgets, recovery and failover, backup restore, recording lifecycle and erasure jobs, deployment rollback, and operations alerts. | A controlled pilot proves provider capacity and practical operations. Runbooks cover support, outage routing, incident response, erasure, and staged branch expansion. |
| 7. Enhancements | Select and implement pilot-driven usability improvements and approved new workflows. | Extend approved integrations and test browser calling if the provider supports it. | Released extras have scoped security tests and clear pilot feedback. The provider-bridged workflow remains the baseline for Tiers 1–3. |

## Completion evidence

Each tier is complete when both teammates can reproduce its demo in staging, CI passes, and the named failure cases have recorded outcomes. Keep one checklist per tier with links to the merged changes, migrations, policy tests, and sanitized demo or provider evidence. Use production-like but synthetic data for development and routine staging tests.

**First working session.** A starts the role shell and two-branch access scenarios. B starts the Laravel environment and opens provider provisioning and validation. Together, lock the scope contract, repository setup, and Tier 1 ticket order. At the end of Tier 3, demo the same lead from import through assignment, real call, disposition, callback, and scoped history, then demonstrate the outbound-number callback and app-down fallback.
