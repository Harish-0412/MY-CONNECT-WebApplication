# MY CONNECT — Hackathon Problem Statement Alignment & Gap Analysis

> **Overall Assessment:** The current repository implements **~60–65%** of the hackathon problem statement.  
> The **enterprise multi-branch foundation, role-based access control, branch-isolated CRM, spreadsheet imports, lead assignment, outbound Exotel/simulated call initiation, mandatory disposition blocking, and follow-up/SLA workflows** are built and verified (corresponding to Tiers 1–2, partial Tier 3, and Tier 4 of [MY-CONNECT-IMPLEMENTATION-PLAN.md](MY-CONNECT-IMPLEMENTATION-PLAN.md)).  
> However, several **mandatory hackathon deliverables** remain missing or use alternative implementations—most notably: **Flutter mobile apps**, **automatic call recording & admin playback**, **live inbound call routing & transfers**, **Super Admin telephony/virtual-number UI management**, **Reports & Analytics (Excel/CSV/PDF exports)**, **Laravel Reverb WebSockets**, and **FCM push notifications**.

---

## 1. Technical Stack Alignment

| Requirement | Current Implementation | Status | Code Evidence |
| :--- | :--- | :--- | :--- |
| **Laravel Backend** | Laravel 13 (`^13.17`), PHP 8.4, Sanctum stateful SPA sessions | **Met (Web)** | [api/composer.json](api/composer.json#L8-L17) |
| **React.js / Next.js Web Frontend** | Next.js 16.5.1 + React 19.3.1 | **Met** | [web/package.json](web/package.json#L15-L25) |
| **Flutter Mobile (Android & iOS)** | Not present in repository; auth controllers require browser sessions (`$request->hasSession()`), and `User` does not use Sanctum `HasApiTokens` for Bearer token auth | **Missing** | [IdentityController.php](api/app/Http/Controllers/IdentityController.php#L163-L166), [User.php](api/app/Models/User.php#L14-L17) |
| **MySQL 8** | MySQL 8.4 configured in Docker Compose | **Met** | [compose.yaml](compose.yaml#L60-L74) |
| **Redis** | Redis 8.6 + Predis used for cache, queues, and sessions | **Met** | [compose.yaml](compose.yaml#L24-L29), [compose.yaml](compose.yaml#L76-L88) |
| **Laravel Reverb / WebSockets** | Not installed; uses Server-Sent Events (SSE) for workforce/revocation events and 3-second polling in the calling workspace | **Divergent** | [WorkforceStreamController.php](api/app/Http/Controllers/WorkforceStreamController.php#L25-L99), [telephony.tsx](web/src/components/telephony.tsx#L130-L139) |
| **Exotel / Plivo Telephony** | Exotel outbound API + webhook verification implemented alongside `FakeTelephonyProvider`; Plivo not implemented | **Partial (Exotel only)** | [ExotelProvider.php](api/app/Telephony/ExotelProvider.php), [TelephonyManager.php](api/app/Telephony/TelephonyManager.php#L19-L26) |
| **Firebase Cloud Messaging (FCM)** | Implemented `FcmService` (HTTP v1 OAuth2 JWT + `fcm_device_tokens` table + `firebase-messaging-sw.js` + `DeliveryOperations` `'fcm'` channel) wired into direct messaging, schedules, task reminders, escalations, and retries | **Met (Web / Backend API)** | [firebase.php](api/config/firebase.php), [FcmService.php](api/app/Workflow/FcmService.php), [DeliveryOperations.php](api/app/Workflow/DeliveryOperations.php#L61-L69), [firebase-messaging-sw.js](web/public/firebase-messaging-sw.js) |
| **Private S3-Compatible Storage** | Configured with `league/flysystem-aws-s3-v3` (`FILESYSTEM_DISK: s3`) and verified by `phase0:check` / `Readiness` | **Met (Infra ready)** | [compose.yaml](compose.yaml#L53-L57), [Readiness.php](api/app/Readiness/Readiness.php#L146-L183) |
| **Cloud Hosting Readiness (AWS/equivalent)** | Containerized multi-service Compose stack (`api`, `worker`, `realtime`, `scheduler`, `web`, `gateway` Caddy, `mysql`, `redis`) with staging profile | **Met** | [compose.yaml](compose.yaml), [compose.staging.yaml](compose.staging.yaml) |

---

## 2. Core Modules (A–G) Evaluation

### A. Super Admin Panel — Partial
- **Implemented:**
  - Organization-wide dashboard ([WorkspaceOverview](web/src/components/ui/workspace-overview.tsx)).
  - Multi-branch, department, and team CRUD with optimistic locking and audit trails ([OrganizationController.php](api/app/Http/Controllers/OrganizationController.php)).
  - Employee and administrator management, MFA enforcement, session revocation, and privileged audit log ([GovernanceController.php](api/app/Http/Controllers/GovernanceController.php)).
  - Global CRM visibility and staging readiness checks ([Readiness.php](api/app/Readiness/Readiness.php)).
- **Missing / Gaps:**
  - **No UI or API to configure central telephony provider accounts or virtual numbers** — Exotel credentials and `EXOTEL_TEST_NUMBERS` come strictly from `.env` ([telephony.php](api/config/telephony.php#L54-L63)).
  - **No authorized call recording playback or management UI/API**.
  - **No consolidated organization-wide calling/conversion reports**.

### B. Branch Admin Panel — Mostly Met
- **Implemented:**
  - Strictly branch-scoped via [WorkforceAccess.php](api/app/Identity/WorkforceAccess.php#L91-L162).
  - Manage branch teams and employees with auto-generated unique retired-never-reused extensions ([EmployeeLifecycle.php](api/app/Identity/EmployeeLifecycle.php#L144-L225)).
  - CSV/XLSX lead imports with preview, validation, formula rejection, duplicate detection, and error export ([CrmImportController.php](api/app/Http/Controllers/CrmImportController.php), [SpreadsheetImport.php](api/app/Crm/SpreadsheetImport.php)).
  - Manual, bulk, and round-robin lead assignment and reassignment ([CrmAssignmentController.php](api/app/Http/Controllers/CrmAssignmentController.php)).
  - Monitor branch calls, dispositions, and follow-up work queues ([telephony.tsx](web/src/components/telephony.tsx), [workflows.tsx](web/src/components/workflows.tsx)).
- **Missing / Gaps:**
  - No call recording playback access for Branch Admins.
  - No branch-level performance reports or Excel/CSV/PDF exports.

### C. Team Leader Panel — Mostly Met
- **Implemented:**
  - Scoped to `branch_id` + `team_id` in [WorkforceAccess.php](api/app/Identity/WorkforceAccess.php#L133-L162).
  - Team member directory, lead assignment/reassignment, team call monitoring, supervisor disposition resolution/correction with mandatory audit reason ([DispositionService.php](api/app/Telephony/DispositionService.php#L110-L256)), and follow-up/SLA escalation tracking ([TaskService.php](api/app/Telephony/TaskService.php)).
- **Missing / Gaps:**
  - No dedicated team conversion & calling productivity analytics view.

### D. Employee Web & Mobile Applications — Web Met / Mobile Missing
- **Implemented (Web):**
  - Individual login and employee dashboard ([WorkspaceOverview](web/src/components/ui/workspace-overview.tsx)).
  - Self-service calling endpoint setup, manual dialling, and assigned-lead dialling ([telephony.tsx](web/src/components/telephony.tsx#L392-L580)).
  - Customer directory, lead profile, timeline, and notes ([customers.tsx](web/src/components/customers.tsx)).
  - Mandatory post-call disposition form with catalog outcomes, lead stage updates, and follow-up scheduling ([DispositionService.php](api/app/Telephony/DispositionService.php#L84-L205)).
  - Follow-up & callback task queues and notification inbox ([communications.tsx](web/src/components/communications.tsx)).
- **Missing / Gaps:**
  - **Org-wide team messaging & notifications:** All active users (`Super Admin`, `Branch Admin`, `Team Leader`, `Employee`) can discover colleagues across roles/branches and exchange threaded direct messages & replies inside the **Inbox & messages** menu with live SSE updates, unread badges, and FCM push delivery ([NotificationController.php](api/app/Http/Controllers/NotificationController.php), [notifications.tsx](web/src/components/notifications.tsx)).
  - **Call incoming alerts & mobile apps:** Browser FCM push + live SSE alerts are active; **Flutter mobile apps (Android & iOS)** are not yet built and backend still uses cookie sessions for browser auth.
  - **Global auto-open disposition modal:** The disposition form renders inline inside `Calling workspace` when `activeCall.state === "terminal"` ([telephony.tsx](web/src/components/telephony.tsx#L685-L767)) rather than popping open globally across other tabs (though backend strictly blocks the next call until disposed).

### E. Cloud Telephony Integration — Partial
- **Implemented:**
  - Exotel `Calls/connect.json` click-to-call bridging and `Calls/{Sid}.json` reconciliation ([ExotelProvider.php](api/app/Telephony/ExotelProvider.php#L47-L161)).
  - Durable webhook inbox (`provider_event_inbox`), idempotent async processing (`ProcessProviderEvent`), monotonic state machine (`requested -> ringing -> connected -> terminal`), stale call reconciliation (`ReconcileStaleCalls`), and outbound admission/DND/consent/quota guards ([CallAdmissionPolicy.php](api/app/Telephony/CallAdmissionPolicy.php)).
- **Missing / Gaps:**
  - **Live inbound routing:** [FakeProvider.php](api/app/Telephony/FakeProvider.php#L9-L35) only runs offline against the synthetic `fixture_customers` table (`php artisan phase0:fake-proof`). There is no live Exotel Passthru/routing webhook endpoint in [api.php](api/routes/api.php) to route real inbound calls to an employee/branch/IVR.
  - **Call transfers:** `call_legs` supports `transfer_order` and `FakeTelephonyProvider` accepts `transferred` events, but there is no live transfer API/UI or Exotel transfer implementation.
  - **Automatic call recording:** Disabled in code (see Business Rule 5).
  - **Real-time call status tracking:** Uses 3-second polling in [telephony.tsx](web/src/components/telephony.tsx#L131-L139) instead of WebSockets/Reverb.

### F. CRM Module — Met
- **Implemented:**
  - Centralized encrypted-phone customer database (`crm_phone_index` HMAC lookup + branch-local `crm_contacts`) ([2026_01_05_000000_create_branch_crm.php](api/database/migrations/2026_01_05_000000_create_branch_crm.php)).
  - Lead creation, manual/bulk/round-robin assignment with optimistic locking & history ([CrmAssignmentController.php](api/app/Http/Controllers/CrmAssignmentController.php)).
  - CSV and XLSX import with preview, formula-injection protection, duplicate handling, and error CSV download ([SpreadsheetImport.php](api/app/Crm/SpreadsheetImport.php), [SpreadsheetReader.php](api/app/Crm/SpreadsheetReader.php)).
  - Interaction history (`crm_lead_events`), configurable catalog (`CrmCatalogController`), follow-up scheduling & SLA escalations ([TaskWorkflow.php](api/app/Workflow/TaskWorkflow.php)), and privacy/consent management ([PrivacyController.php](api/app/Http/Controllers/PrivacyController.php)).

### G. Reports and Analytics — Missing (Major Gap)
- **Implemented:**
  - Basic 14-day enquiry count chart and workforce summary in [DashboardController.php](api/app/Http/Controllers/DashboardController.php) and [workspace-overview.tsx](web/src/components/ui/workspace-overview.tsx).
  - Import error CSV export in [ImportErrorExport.php](api/app/Crm/ImportErrorExport.php).
- **Missing:**
  - Branch-wise and employee-wise performance reports.
  - Incoming and outgoing call reports (answered, missed, failed).
  - Call duration and lead conversion reports.
  - Follow-up and productivity reports.
  - Export in **Excel (XLSX), CSV, and PDF** (no PDF or XLSX writer libraries in [api/composer.json](api/composer.json)).

---

## 3. Compliance with the 10 Important Business Rules

| # | Business Rule | Status | Codebase Reality |
| :--- | :--- | :--- | :--- |
| **1** | Only Super Admin can manage the central telephony provider account | **Partial** | Only Super Admins (`governance.manage`) can access Readiness and provider inbox/reconciliation ([api.php](api/routes/api.php#L116-L120), [TelephonyController.php](api/app/Http/Controllers/TelephonyController.php#L185-L198)), **but** credentials are configured via `.env`, not a Super Admin UI/API. |
| **2** | Organisation must maintain only two central virtual numbers | **Partial** | `EXOTEL_TEST_NUMBERS` accepts comma-separated numbers and `Readiness` checks "Two approved Exotel numbers", **but** code does not enforce a strict limit of 2 numbers or distinguish **1 incoming** vs. **1 outgoing** number (`defaultCallerId()` uses `$numbers[0]`: [ExotelProvider.php](api/app/Telephony/ExotelProvider.php#L25-L30)). |
| **3** | Branches must not have separate telephony accounts or numbers | **Met** | Branches have no telephony credentials or virtual numbers; all calls share the single global configuration in [telephony.php](api/config/telephony.php). |
| **4** | Every employee must have an individual login and unique extension | **Partial** | Individual logins and globally unique retired-never-reused extensions (`extension_reservations`) exist, **but** [EmployeeLifecycle.php](api/app/Identity/EmployeeLifecycle.php#L153-L155) only allocates extensions to `team_leader` and `employee` (`requiresTeam()`), leaving `super_admin` and `branch_admin` with `extension = null`. |
| **5** | All eligible calls must be recorded automatically | **Not Met** | [CallService.php](api/app/Telephony/CallService.php#L241) hardcodes `'recording_eligible' => false` and [CallService.php](api/app/Telephony/CallService.php#L308) sends `'record' => false` to Exotel. `call_recordings` table and `upsertRecordingRef()` exist, but there is no S3 recording download/ingestion job. |
| **6** | Employees must not have access to call recordings | **Met (by omission)** | [CallService::presentSession](api/app/Telephony/CallService.php#L670-L712) excludes all recording fields/hints from call payloads, and no employee recording endpoint exists. |
| **7** | Recording access must be restricted to authorised administrators | **Not Met (Missing Playback)** | `recording_access_logs` table exists ([2026_01_11_000000_create_telephony_core.php](api/database/migrations/2026_01_11_000000_create_telephony_core.php#L212-L225)), **but** no administrator playback endpoint or UI exists yet. |
| **8** | Call disposition must open automatically after call disconnection | **Partial** | Backend creates a `pending` disposition on terminal call state and blocks the next outbound call ([CallAdmissionPolicy.php](api/app/Telephony/CallAdmissionPolicy.php#L151-L159)). In the web UI ([telephony.tsx](web/src/components/telephony.tsx#L685-L767)), the disposition form opens inline on the Calling workspace when `activeCall.state === "terminal"`, rather than as a global modal across all pages. |
| **9** | Call details and follow-ups must be saved in the CRM | **Partial** | Follow-up tasks (`tasks`), disposition notes, and lead stage updates (`crm_lead_events`) are saved ([DispositionService.php](api/app/Telephony/DispositionService.php#L138-L165), [L373-L413](api/app/Telephony/DispositionService.php#L373-L413)), **but** [CrmController::lead](api/app/Http/Controllers/CrmController.php#L51-L69) does not include `call_sessions` in the lead profile timeline. |
| **10** | Branch-level data must remain isolated and secure | **Met** | Enforced across queries via [WorkforceAccess.php](api/app/Identity/WorkforceAccess.php), encrypted phone storage + org-scoped HMAC `crm_phone_index`, branch-scoped imports, and instant session/SSE revocation on role/branch change or offboarding. |

---

## 4. Prioritized Action Plan to Reach 100% Alignment

1. **Enable & Wire Call Recordings (Rules 5 & 7):**
   - Set `recording_eligible => true` and pass `'record' => true` in `CallService::initiate()` under org policy.
   - Add a queued job triggered by `CallLifecycleService::upsertRecordingRef()` to fetch recordings from Exotel and store them privately in S3 (`Storage::disk('s3')`).
   - Implement an administrator-only playback endpoint (Super Admin / authorized Branch Admin) that logs every access into `recording_access_logs` with a reason and returns a short-lived signed S3 URL, plus an audio player in the UI.
2. **Super Admin Telephony Settings UI & 2-Number Enforcement (Rules 1 & 2):**
   - Add a Super Admin-only configuration table, API, and UI to manage the central telephony account and strictly enforce **2 central virtual numbers** (1 incoming, 1 outgoing) with zero branch overrides.
3. **Live Inbound Routing & Call Transfers (Module E):**
   - Add a live Exotel Passthru/routing endpoint in `api/routes/api.php` that resolves callers via `ContactPhones::lookup()`, routes to the assigned employee/branch queue/IVR, creates inbound `call_sessions`, and supports live call transfers (`call_legs`).
4. **Reports & Analytics + Excel/CSV/PDF Exports (Module G):**
   - Build a `ReportController` for branch-wise and employee-wise call metrics (inbound/outbound, answered/missed/failed, duration, lead conversions, follow-ups/productivity).
   - Add CSV, XLSX, and PDF export endpoints and a Reports section in Next.js.
5. **Laravel Reverb WebSockets (Tech Stack):**
   - Install `laravel/reverb` + Echo/Pusher for real-time call state updates and incoming call popups (replacing 3-second polling; inbox/workforce updates currently use SSE + FCM).
6. **Flutter Mobile App & Sanctum Token Auth (Module D & Tech Stack):**
   - Add `HasApiTokens` to `User.php` and mobile token auth endpoints.
   - Build the Flutter Android/iOS app in `mobile/` with employee login, assigned-lead & manual calling, FCM incoming call alerts, auto-opening post-call disposition modal, and follow-up management.
7. **Final UX & Schema Polish (Rules 4, 8, 9):**
   - Allocate unique extensions to all employee roles (or clarify admin extension policy) in `EmployeeLifecycle.php`.
   - Render a global auto-opening disposition modal in the web shell whenever a call disconnects with a pending disposition.
   - Merge `call_sessions` into the lead timeline returned by `CrmController::lead()`.
