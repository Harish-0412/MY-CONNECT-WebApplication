# MY CONNECT — Complete Project Audit Report (Tiers 1–4)

**Audit Type:** Inspection-Only, Evidence-Based Architectural, Functional, QA, and Security Audit  
**Repository:** `d:\Fazmina\MY-CONNECT-WebApplication`  
**Audited Commit:** `6df3a77` (`Enable FCM push notifications and org-wide inbox messaging`)  
**Initial Git Working Tree:** Clean (`On branch main`, up to date with `origin/main`, nothing to commit)  
**Final Git Working Tree:** Zero source/config/migration modifications; 1 untracked deliverable file added (`TIER_1_TO_4_AUDIT_REPORT.md`)

> [!IMPORTANT]
> **Verification Environment Constraint:** In this local Windows inspection environment, `php`, `composer`, `pnpm`, `api/vendor/`, `web/node_modules/`, `api/database/database.sqlite`, `.env`, and a reachable Docker Engine daemon were not available (and package installation, migrations, or data-altering setup commands are prohibited under audit rules). Consequently, **no automated tests, builds, linters, typechecks, migrations, or E2E browser specs could be executed (`VERIFIED COMPLETE` count = 0)**. Runtime statuses below reflect static code, route, schema, configuration, test, and UI inspection, with execution explicitly marked `IMPLEMENTED BUT NOT VERIFIED`, `PARTIALLY IMPLEMENTED`, `NOT IMPLEMENTED`, `BLOCKED`, or `FAILED` (where defects were proven statically).

---

## 1. Executive Summary

The repository implements an ambitious **modular monolith** (`api/` on Laravel 13.17 / PHP 8.4 + `web/` on Next.js 16.5.1 / React 19.3.1, fronted by Caddy 2.11.9) targeting Tiers 1–4 of the MY CONNECT specification. However, **Tiers 1–4 are NOT complete**, **none of the test suites could be run in this environment**, and **Tier 5 must NOT be started (`NO-GO`)** until critical functional defects, security vulnerabilities, and missing core Tier 2–4 requirements are remediated and executed against a full test harness.

### High-Level Tier Readiness

| Tier | Scope | Implementation Assessment | Primary Blockers / Gaps |
| :--- | :--- | :--- | :--- |
| **Tier 1** | Enterprise Foundation | Strongest tier, mostly built (`IMPLEMENTED BUT NOT VERIFIED`), with targeted defects | Branch/team deletion FK omissions cause 500s instead of 409 `STRUCTURE_IN_USE`; all roles receive `telephony.manual_dial` unconditionally; admins (`super_admin`, `branch_admin`) receive `extension = null` |
| **Tier 2** | CRM & Lead Operations | Core contacts/leads/imports/assignments/privacy built, but contains **Critical/High bugs & missing features** | Same-branch ambiguous phone import silently accepts/creates duplicate contacts (`SpreadsheetImport.php`); `+`, `-`, `\t`, `\r` formula prefixes pass import validation; imported leads skip task workflow & auto-assignment; **no CRM lead search/filter list API**, **no general lead/customer export**; privacy erasure retains encrypted phone, import payloads, call destinations, and recordings |
| **Tier 3** | Telephony | Outbound bridged calling, state machine, pending disposition block, and webhook inbox built; **major requirements missing** | **No live inbound call webhook/routing or transfer endpoint**; **call recording disabled** (`'record' => false`, no S3 fetch job, **no admin playback endpoint/UI**); **no availability state UI/API** or **routing schedules/holidays API/UI** (tables exist unused); **no usage/balance collection**; staging webhook auth bypass & cross-tenant inbox leak; stale E2E spec (`calling-ui.spec.ts`) |
| **Tier 4** | Workflow Automation | Tasks, policies, schedules, FCM + inbox delivery, delivery ops UI, and retry/proof commands built with **logic gaps** | **Escalation engine only evaluates `related_type === 'schedule'`**, never overdue CRM/callback tasks; `'escalated'` notifications cannot be acknowledged (404); retry job polls `notifications.status = 'failed'`, which is never set on inbox or FCM failures; OpenAPI schema and GitHub Pages preview omit all Tier 4 endpoints |

### Audit Status Totals (Across 60 Audited Capabilities)
- `VERIFIED COMPLETE`: **0** (execution blocked by missing local runtime/dependencies)
- `IMPLEMENTED BUT NOT VERIFIED`: **29**
- `PARTIALLY IMPLEMENTED`: **17**
- `NOT IMPLEMENTED`: **9**
- `BLOCKED`: **3** (external Firebase Auth/Firestore, Exotel live API, live FCM push delivery)
- `FAILED` (Defect Proven Statically): **2** (`SpreadsheetImport` ambiguous phone duplicate creation; `calling-ui.spec.ts` stale selectors)

---

## 2. Actual Technology Stack

| Layer | Technology & Version / Details | Evidence |
| :--- | :--- | :--- |
| **Frontend Framework** | Next.js `16.5.1` (App Router + optional static export when `NEXT_PUBLIC_PAGES_PREVIEW=true`), React `19.3.1`, React DOM `19.3.1` | `web/package.json` (`1–38`), `web/next.config.ts` (`1–35`) |
| **Frontend Language & UI** | TypeScript `^5.9.3`, CSS Modules + global CSS, `lucide-react` `^1.88.0`, `motion` `^15.0.1`, `qrcode` `^1.5.4`, `@paper-design/shaders-react` `^0.0.84` | `web/package.json` |
| **Frontend Auth / Client Cloud** | Firebase Web SDK `^13.4.0` (Firebase Auth + Firestore `workspaceOnboarding/{uid}` + FCM service worker `web/public/firebase-messaging-sw.js`) | `web/package.json`, `web/src/lib/firebase.ts` (`1–120`), `firestore.rules` (`1–26`) |
| **Frontend OpenAPI Typing** | `openapi-typescript` `7.13.0` generating `web/src/lib/api-schema.ts` from `contracts/openapi.yaml` | `web/package.json`, `contracts/openapi.yaml`, `web/src/lib/api.ts` |
| **Backend Framework** | Laravel `^13.17` on PHP `^8.4` (`php:8.4-apache-bookworm` in Docker) | `api/composer.json` (`1–65`), `api/Dockerfile` (`1–33`) |
| **Backend Key Packages** | `laravel/sanctum` `^4.0`, `league/flysystem-aws-s3-v3` `^3.0`, `giggsey/libphonenumber-for-php-lite` `^9.0`, `predis/predis` `^3.0` | `api/composer.json` |
| **Database** | **MySQL `8.4`** (`utf8mb4` / `utf8mb4_unicode_ci`) in Compose/staging; **SQLite `:memory:`** (`transaction_mode: IMMEDIATE`, foreign keys enabled) for PHPUnit tests | `compose.yaml` (`1–175`), `api/config/database.php` (`1–100`), `api/phpunit.xml` (`1–39`) |
| **Authentication Mechanism** | Dual path: (1) Firebase ID token verification via Google Identity Toolkit (`accounts:lookup`) exchanged for stateful Laravel cookie session, + (2) Legacy email/password authentication, plus Sanctum stateful origin/CSRF checks and local-only `demo/session` (`Phase 0`). No Sanctum Bearer `HasApiTokens` on `User`. | `api/app/Models/User.php` (`1–36`), `api/app/Identity/FirebaseIdentity.php` (`1–79`), `api/app/Http/Middleware/RequireIdentitySession.php` (`1–47`) |
| **Authorization & RBAC** | 4 fixed roles (`super_admin`, `branch_admin`, `team_leader`, `employee`) mapped to explicit ability strings in `WorkforceAccess::permissions()` + tenant/branch/team/owner SQL scoping and optimistic `lock_version` checks | `api/app/Identity/WorkforceAccess.php` (`1–163`) |
| **Queue & Scheduler** | Redis (`predis`) queue connection (`default`, `telephony` mentioned in `telephony.php`) with dedicated `worker` container (`artisan queue:work`) and `scheduler` container (`artisan schedule:work`); `phpunit.xml` runs `QUEUE_CONNECTION=sync` | `api/config/queue.php` (`1–129`), `compose.yaml`, `api/routes/console.php` (`1–105`) |
| **Cache & Real-Time** | **Cache:** Redis `8.6` (`predis`). **Real-time:** Dedicated `realtime` container serving SSE (`GET /api/v1/workforce/events`, 1-second DB poll of `workforce_events`) for revocation, workforce changes, and direct messages; **3-second HTTP polling** in Telephony UI; **FCM HTTP v1** push (`FcmService` + `firebase-messaging-sw.js`). **Laravel Reverb is NOT installed.** | `compose.yaml`, `api/config/cache.php` (`1–136`), `api/app/Http/Controllers/WorkforceStreamController.php` (`1–188`), `web/src/components/telephony.tsx`, `api/app/Workflow/FcmService.php` (`1–514`) |
| **Telephony Integration** | Adapter via `TelephonyManager` (`FakeTelephonyProvider` & `ExotelProvider`); Plivo not implemented | `api/config/telephony.php` (`1–64`), `api/app/Telephony/TelephonyManager.php` (`1–32`), `api/app/Telephony/ExotelProvider.php` (`1–347`) |
| **File & Recording Storage** | S3-compatible private disk (`league/flysystem-aws-s3-v3`, `FILESYSTEM_DISK=s3`), local **SeaweedFS** (`chrislusf/seaweedfs`) in `compose.yaml`; no S3 recording writer/reader implemented yet | `api/config/filesystems.php` (`1–81`), `compose.yaml` |
| **Email Transport** | Local **Mailpit** (`axllent/mailpit`) SMTP in Compose + custom HTTPS `BrevoTransport` (`https://api.brevo.com/v3/smtp/email`) | `compose.yaml`, `api/app/Mail/BrevoTransport.php` (`1–77`), `api/config/mail.php` (`1–100`) |
| **Reverse Proxy / Gateway** | **Caddy `2.11.9`** routing `/api/v1/workforce/events` -> `realtime`, `/api/*`, `/sanctum/csrf-cookie`, `/up` -> `api`, everything else -> `web` | `infra/Caddyfile` (`1–19`), `compose.yaml` |
| **Deployment & CI/CD** | Docker Compose (`compose.yaml`, `compose.override.yaml`, `compose.staging.yaml`) + GitHub Actions workflow `.github/workflows/phase0.yml` | `compose*.yaml`, `.github/workflows/phase0.yml` (`1–106`) |
| **Testing & Lint Tools** | **Backend:** PHPUnit `^12.5.12`, Mockery `^1.6`, Laravel Pint `^1.27`. **Frontend:** ESLint `^9.39.0` (`eslint-config-next`), TypeScript `tsc --noEmit`, Playwright `1.65.2` + `@axe-core/playwright` `4.14.1`. No Jest/Vitest frontend unit test runner configured. | `api/composer.json`, `web/package.json`, `.github/workflows/phase0.yml` |

---

## 3. Actual Repository Structure

```text
MY-CONNECT-WebApplication/
├── .github/workflows/phase0.yml       # CI pipeline (contract diff, lint, typecheck, phpunit, staging E2E)
├── .env.example / .env.staging.example
├── compose.yaml                       # Core stack: gateway, api, worker, realtime, scheduler, web, mysql, redis, s3, mailpit
├── compose.override.yaml / compose.staging.yaml
├── contracts/openapi.yaml             # OpenAPI spec (76 paths; omits some Telephony & all Tier 4 notification/schedule paths)
├── docs/                              # Architecture & handoff notes (branch-crm, crm-import-rules, identity-workforce, etc.)
├── firebase.json / firestore.rules    # Firestore rules for workspaceOnboarding/{uid}
├── fixtures/                          # phase0.json (seed fixture) and fake-events.json
├── infra/Caddyfile                    # Reverse proxy rules
├── scripts/init-local.mjs             # Local .env secret generator
├── api/                               # Laravel 13 backend
│   ├── app/
│   │   ├── Crm/                       # AssignmentEngine, ContactPhones, ImportErrorExport, LeadCatalog, PrivacyCases, SpreadsheetImport, SpreadsheetReader
│   │   ├── Http/
│   │   │   ├── Controllers/           # 19 controllers (Identity, Registration, Organization, Employee, Governance, CRM*, Telephony*, Workflow, Schedule, Notification, Readiness, Workspace, Dashboard, DemoSession)
│   │   │   └── Middleware/            # RequireIdentitySession.php
│   │   ├── Identity/                  # BrowserIdentity, EmployeeLifecycle, FirebaseIdentity, InvitationService, LastActiveSuperAdmin, PrivilegedAudit, StructureInUse, SuperAdminGovernance, WorkforceAccess, WorkforceEvents, WorkspaceRegistration
│   │   ├── Jobs/                      # BackfillLeadTasks, DeliverDueSchedules, DeliverTaskReminders, InfrastructureProbe, ProcessEscalations, ProcessNotificationRetries, ProcessProviderEvent, ReconcileStaleCalls
│   │   ├── Mail/                      # AccountLinkMail, BrevoTransport
│   │   ├── Models/User.php
│   │   ├── Notifications/AccountLink.php
│   │   ├── Readiness/Readiness.php
│   │   ├── Rules/BusinessTimezone.php
│   │   ├── Support/TlsBundle.php
│   │   ├── Telephony/                 # CallAdmissionPolicy, CallLifecycleService, CallService, DispositionService, ExotelProvider, FakeProvider, FakeTelephonyProvider, NormalizedProviderEvent, ProviderDispatchResult, TaskService, TelephonyManager, TelephonyProvider
│   │   └── Workflow/                  # DeliveryOperations, EscalationEngine, FcmService, LegacyScheduleBackfill, NotificationService, RetryPolicy, ScheduleService, TaskPolicy, TaskWorkflow, Tier4Proof, WorkerStatus
│   ├── config/                        # 15 config files (crm, firebase, identity, phase0, readiness, telephony, etc.)
│   ├── database/
│   │   ├── migrations/                # 22 migrations covering users/cache/jobs + Tiers 1–4
│   │   └── seeders/DatabaseSeeder.php
│   ├── routes/                        # api.php, console.php, web.php, workforce.php
│   └── tests/Feature/                 # 14 feature test classes (15 total files with TestCase.php)
└── web/                               # Next.js 16 frontend
    ├── e2e/                           # Playwright specs: calling-ui.spec.ts, tier1.spec.ts, workspace.spec.ts
    ├── public/firebase-messaging-sw.js
    └── src/
        ├── app/                       # Routes: /, /welcome, /signin, /register, /activate, /forgot-password, /reset-password, /organization, /demo
        ├── components/                # LiveWorkspace, Workspace, WorkspaceDashboard, WorkspaceOverview, Organization, Workforce, Governance, IdentityForms, FirebaseAccess, Customers, CatalogSettings, Imports, Assignments, Privacy, Telephony, Readiness, Communications, Notifications, Schedules, Workflows, DeliveryOperations, DataTable, etc.
        └── lib/                       # api.ts, api-schema.ts, firebase.ts, fixture.ts, pages-preview.ts, workspace-labels.ts
```

---

## 4. Existing Architecture and Data Flow

### Frontend-Backend Communication & Auth Flow
1. **Transport:** Browser requests hit same-origin Caddy (`:8080` locally, `:80` in Docker gateway), or Next.js `rewrites` in non-export dev mode (`web/next.config.ts`). JSON requests in `web/src/lib/api.ts` call `/api/v1/*` with `credentials: "include"`, `X-Requested-With: XMLHttpRequest`, `Origin`, `Referer`, and Sanctum CSRF cookie `X-XSRF-TOKEN` fetched from `/sanctum/csrf-cookie` before state-changing requests.
2. **Response & Error Envelope:** Controllers return `{"data": ..., "meta": ...}` on success, or standardized errors (`401 UNAUTHENTICATED`, `403 FORBIDDEN`, `404 NOT_FOUND`, `409 CONFLICT` / `STRUCTURE_IN_USE`, `422 VALIDATION_FAILED`, `429 RATE_LIMITED`) formatted globally in `api/bootstrap/app.php` (`1–69`). `usePanel` (`web/src/components/management-panel.tsx`, `14–45`) catches `401` to trigger session expiry and refreshes lists on `409 CONFLICT` / `404`.
3. **Authentication Paths:**
   - **Firebase Auth:** Client signs in via Firebase Auth SDK (`web/src/lib/firebase.ts`), optionally completes Firestore onboarding draft in `workspaceOnboarding/{uid}`, then `POST /api/v1/firebase/session` validates the Firebase ID token via `FirebaseIdentity` (calls `identitytoolkit.googleapis.com/v1/accounts:lookup`), resolves/binds the `users`/`employees` record, creates a stateful Laravel cookie session with `identity.version` & `identity.firebase_exp`.
   - **Legacy / Local Auth:** `POST /api/v1/identity/session` (`IdentityController`) authenticates `email` + `password`,, and tracks `users.session_version`.
   - **Session Gate:** Protected routes run `auth:sanctum` + `RequireIdentitySession` (`api/app/Http/Middleware/RequireIdentitySession.php`), which verifies `user->session_version`, checks `revoked:user:{id}` cache key, rejects expired Firebase tokens, and enforces email verification.
4. **Authorization & Tenant Scope:** Controllers call `WorkforceAccess::actor()` (read) or `WorkforceAccess::lockActor()` (write inside `DB::transaction`, using `lockForUpdate()`). `WorkforceAccess::permissions()` computes abilities per role, and `scopeDirectoryQuery()` / `ensureCanManageEmployee()` constrain queries by `organization_id`, `branch_id`, `team_id`, or `id`.
5. **Real-Time & Background Jobs:** Domain mutations append `workforce_events` rows (`WorkforceEvents::record()`). The `realtime` service runs `WorkforceStreamController` (SSE), polling `workforce_events` every 1 second and immediately closing the stream with a `revoked` event on `access_revoked`. Scheduled tasks (`api/routes/console.php`) dispatch queue jobs (`DeliverDueSchedules`, `DeliverTaskReminders`, `ProcessEscalations`, `ProcessNotificationRetries`, `ReconcileStaleCalls`).

---

## 5. Tier 1 Feature-by-Feature Audit

| Feature | Status | Evidence & Code Locations | Notes / Missing / Broken | Severity | Blocks T5–7 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Authentication & Session Handling** | `IMPLEMENTED BUT NOT VERIFIED` | `IdentityController.php`, `RegistrationController.php`, `FirebaseIdentity.php`, `BrowserIdentity.php`, `RequireIdentitySession.php`, `api/tests/Feature/IdentityWorkforceTest.php`, `FirebaseOnboardingTest.php` | Dual Firebase + Legacy cookie session works statically; however `FirebaseIdentity` relies on live Google Toolkit HTTP call rather than local JWT verification, and no `HasApiTokens` Bearer auth exists for mobile clients. | Medium | No (unless T5–7 requires mobile Bearer tokens) |
| **Four Roles (`super_admin`, `branch_admin`, `team_leader`, `employee`)** | `PARTIALLY IMPLEMENTED` | `WorkforceAccess.php` (`68, 80`), `config/telephony.php` (`18`) | Core RBAC matrix maps capabilities per role, **but** `WorkforceAccess.php` lines 68 & 80 unconditionally grant `telephony.manual_dial` to ALL 4 roles when `TELEPHONY_ALLOW_MANUAL_DIAL` defaults to `true`, violating plan rules requiring manual dial restriction unless explicitly enabled. | Medium | No |
| **Organization & Branch Management** | `PARTIALLY IMPLEMENTED` | `OrganizationController.php` (`133–142`), `web/src/components/organization.tsx`, `OrganizationWorkspaceTest.php` | CRUD + optimistic locking (`lock_version`) + timezone validation (`BusinessTimezone.php`). **Broken FK guard:** `OrganizationController.php` lines 133–142 omit 14 tables with foreign keys to `branches` (`crm_import_batches`, `crm_assignments`, `crm_assignment_cursors`, `crm_privacy_requests`, `crm_lead_references`, `call_sessions`, `call_legs`, `call_admissions`, `call_dispositions`, `call_recordings`, `tasks`, `employee_availability`, `routing_schedules`, `routing_holidays`) and 6 tables referencing `teams`, causing raw SQL FK 500 errors instead of 409 `STRUCTURE_IN_USE`. | High | Yes |
| **Department & Team Management** | `PARTIALLY IMPLEMENTED` | `OrganizationController.php` (`133–142`), `2026_01_04_000000_add_organization_structure.php`, `2026_12_10_000000_add_structure_details.php` | Department/team CRUD, membership, and leader controls exist, subject to the same `'teams'` incomplete FK check list above. | Medium | No |
| **Employee Onboarding, Invitation & Activation** | `IMPLEMENTED BUT NOT VERIFIED` | `EmployeeController.php`, `EmployeeLifecycle.php`, `InvitationService.php`, `AccountLink.php`, `AccountLinkMail.php`, `web/src/app/activate/page.tsx`, `web/src/components/invitation-link.tsx` | Token hashing, single-use expiry, email/Firebase invite acceptance, and activation coded. Cannot run runtime/mail verification locally. | Medium | No |
| **Employee Lifecycle & Offboarding** | `IMPLEMENTED BUT NOT VERIFIED` | `EmployeeLifecycle.php`, `LastActiveSuperAdmin.php`, `GovernanceController.php`, `RevocationGovernanceTest.php` | Offboarding blocks leaving zero active Super Admins, increments `session_version`, retires extension without reuse, and sets `revoked:user:{id}` cache. | Low | No |
| **Employee Availability** | `NOT IMPLEMENTED` | `api/database/migrations/2026_01_11_000000_create_telephony_core.php` (`227`) | `employee_availability` table schema exists in migration, **but zero models/services/controllers/routes/UI exist** to view or update `Available`, `On call`, `Wrap-up`, `Break`, or `Offline` status. | High | Yes |
| **Extension Allocation & Assignment History** | `PARTIALLY IMPLEMENTED` | `EmployeeLifecycle.php`, `HACKATHON-ALIGNMENT-ANALYSIS.md` (`106`) | Unique retired-never-reused extensions (`extension_reservations`) exist, **but** only allocated to `team_leader` and `employee` (`requiresTeam()`), leaving `super_admin` and `branch_admin` with `extension = null`. `employees.extension_history` column/history table vs `extension_reservations` audit exists. | Low | No |
| **Org, Branch, Team & Personal Access Scope** | `IMPLEMENTED BUT NOT VERIFIED` | `WorkforceAccess.php`, `WorkspaceController.php`, `DashboardController.php`, `WorkspaceTest.php` | Server-side directory and dashboard queries filter by actor scope (`organization_id`, `branch_id`, `team_id`, `id`) regardless of forged query params (`WorkspaceTest.php` lines 37–38). | High | No |
| **Backend Authorization & Scoped DB Queries** | `PARTIALLY IMPLEMENTED` | `WorkforceAccess.php`, `CrmController.php`, `CallService.php` (`619–626`), `WorkflowController.php`, `ScheduleController.php` | Generally enforced server-side, **except** `CallService::inbox()` (`619–626`) queries global `provider_event_inbox` without `organization_id` isolation (see Section 12). | Critical | Yes |
| **Audit Logging** | `IMPLEMENTED BUT NOT VERIFIED` | `PrivilegedAudit.php`, `GovernanceController.php`, `2026_01_03_000000_create_workforce_events_and_privileged_audit.php` | Privileged actions (role changes, revocations, structure mutations, governance actions) record immutable `privileged_audit_logs`. | Low | No |
| **Session & Real-Time Channel Revocation** | `IMPLEMENTED BUT NOT VERIFIED` | `RequireIdentitySession.php`, `WorkforceStreamController.php`, `SuperAdminGovernance.php`, `RevocationGovernanceTest.php` | Increments `users.session_version`, caches revocation marker, emits `access_revoked` SSE event to force stream close, removes FCM tokens on logout. | High | No |
| **Role-Specific Navigation & Screens** | `IMPLEMENTED BUT NOT VERIFIED` | `web/src/components/workspace.tsx`, `live-workspace.tsx`, `ui/workspace-dashboard.tsx` | Role capabilities dynamically hide/show workspace sections; backend authorization gates API endpoints independently (except leaks noted in Security). | Low | No |

---

## 6. Tier 2 Feature-by-Feature Audit

| Feature | Status | Evidence & Code Locations | Notes / Missing / Broken | Severity | Blocks T5–7 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Customer Creation & Management** | `IMPLEMENTED BUT NOT VERIFIED` | `CrmController.php`, `ContactPhones.php`, `web/src/components/customers.tsx`, `BranchCrmTest.php` | Encrypted phone (`Crypt::encryptString`) + org-scoped HMAC `crm_phone_index`; branch-scoped `crm_contacts`. | High | No |
| **Lead Creation & Management** | `IMPLEMENTED BUT NOT VERIFIED` | `CrmController.php` (`127–158`), `web/src/components/customers.tsx`, `BranchCrmTest.php` | Interactive lead creation links customer, invokes `AssignmentEngine::autoOwner()`, appends `crm_lead_events`, and calls `TaskWorkflow::syncLead()`. | High | No |
| **Customer & Lead Relationships** | `PARTIALLY IMPLEMENTED` | `CrmController.php`, `HACKATHON-ALIGNMENT-ANALYSIS.md` (`111`) | Leads reference `contact_id` cleanly, **but** `CrmController::lead()` profile timeline does not include `call_sessions` history, forcing users to switch views to see call history. | Medium | No |
| **Lead Pipeline & Status Transitions** | `IMPLEMENTED BUT NOT VERIFIED` | `CrmCatalogController.php`, `LeadCatalog.php`, `DispositionService.php`, `CrmCatalogTest.php` | Configurable per-branch/org pipeline stages, sources, campaigns, and terminal outcomes; stage updates append immutable `crm_lead_events`. | Medium | No |
| **Lead Import Workflow** | `PARTIALLY IMPLEMENTED` | `CrmImportController.php`, `SpreadsheetImport.php` (`367–387`), `web/src/components/imports.tsx`, `Tier2OperationsTest.php` | Supports CSV/XLSX preview, commit, idempotency key, and error download, **but:** (1) runs **synchronously** inside HTTP request (timeout risk on large files); (2) `SpreadsheetImport::createLead()` (`367–387`) **skips** `TaskWorkflow::syncLead()` and `AssignmentEngine::autoOwner()`, leaving imported leads with no intake tasks or round-robin owner. | High | Yes |
| **Spreadsheet Validation & Injection Protection** | `PARTIALLY IMPLEMENTED` | `SpreadsheetImport.php` (`234–235`), `SpreadsheetReader.php`, `ImportErrorExport.php` | CSV error export (`ImportErrorExport.php`) neutralizes `["\t", "\r", '=', '+', '-', '@']`, **but** import cell sanitizer (`SpreadsheetImport.php` lines 234–235) only rejects `/^[=@]/`, allowing `+`, `-`, `\t`, and `\r` formula-prefixed payloads into DB. | High | Yes |
| **Duplicate Detection (Import)** | `FAILED` | `SpreadsheetImport.php` (`288–350`) | **Critical Logic Bug:** Line 288 checks `if ($errors !== [])` BEFORE phone/name matching at lines 298–305. When same-branch phone matches another contact with a different name, line 304 appends `'This phone matches a different contact in this branch...'` to `$errors`, **but `$errors` is never checked again** — line 345 returns `'status' => 'accepted', 'errors' => [], 'contact_id' => null`, silently creating duplicate contacts instead of routing to manual `review`. | Critical | Yes |
| **Assignment & Reassignment (Manual / Bulk / Round-Robin)** | `PARTIALLY IMPLEMENTED` | `CrmAssignmentController.php`, `AssignmentEngine.php` (`65–69, 96–100, 175`), `web/src/components/assignments.tsx` | Supports manual, bulk, and persistent cursor round-robin. **Bugs:** (1) `assign()` (`65–69`) and `roundRobin()` (`96–100`) idempotency keys return `assigned => 0` early without verifying request payload matches; (2) line 175 writes `$manager->name ?? 'Administrator'` where `WorkforceAccess::lockActor()` selects only `employees.*` (no `name`), so offboarding reassignment history always logs `'Administrator'`. | Medium | No |
| **Assignment History** | `IMPLEMENTED BUT NOT VERIFIED` | `AssignmentEngine.php`, `2026_01_08_000000_create_crm_operations.php`, `Tier2OperationsTest.php` | Records `crm_assignments` and `crm_lead_events` audit entries on assignment changes. | Low | No |
| **Campaign Management** | `IMPLEMENTED BUT NOT VERIFIED` | `CrmCatalogController.php`, `LeadCatalog.php`, `web/src/components/catalog-settings.tsx` | Org/branch campaign CRUD (`crm_catalog`), optimistic locking, active toggle. | Low | No |
| **Lead Source Management** | `IMPLEMENTED BUT NOT VERIFIED` | `CrmCatalogController.php`, `LeadCatalog.php`, `web/src/components/catalog-settings.tsx` | Org/branch lead source CRUD + active toggle. | Low | No |
| **Contact Preferences & Consent** | `IMPLEMENTED BUT NOT VERIFIED` | `PrivacyController.php`, `PrivacyCases.php`, `CallAdmissionPolicy.php`, `web/src/components/privacy.tsx` | DND/call-consent toggles persisted per contact and enforced prior to outbound call admission. | High | No |
| **Privacy Request Intake & Erasure** | `PARTIALLY IMPLEMENTED` | `PrivacyController.php`, `PrivacyCases.php` (`160–166`) | Intake/review/completion workflow exists, **but erasure (`160–166`) is incomplete/non-compliant:** updates only `crm_contacts.name => 'Erased contact'` & `erased_at`, **leaving PII in** `crm_contacts.encrypted_phone`, `crm_import_rows.encrypted_phone`, `crm_import_rows.payload`, `crm_privacy_requests.subject_name`, `call_sessions.encrypted_destination`, and any `call_recordings` (and fails to erase unlinked ambiguous contacts when `contact_id === null`). | High | Yes |
| **Search & Filtering (Leads / Contacts)** | `NOT IMPLEMENTED` | `api/routes/api.php` (`58–87`), `CrmController.php` (`30`) | **No `GET /crm/leads` list/search/filter endpoint exists** (no filter by stage, owner, source, campaign, date, phone). `CrmController::contacts()` line 30 searches only `crm_contacts.name`. | High | Yes |
| **Export Permissions & General CRM Exports** | `NOT IMPLEMENTED` | `api/routes/api.php`, `CrmImportController.php`, `ImportErrorExport.php` | Only `GET /crm/imports/{id}/errors` CSV exists. **No general CRM lead/customer export endpoint**, **no `crm.export` permission**, and no XLSX/PDF export library installed in `api/composer.json`. | High | Yes |
| **Cross-Branch Data Isolation** | `IMPLEMENTED BUT NOT VERIFIED` | `WorkforceAccess.php`, `CrmController.php`, `SpreadsheetImport.php`, `BranchCrmTest.php` | Branch admins, team leaders, and employees cannot query other branches' contacts, leads, imports, or assignments; shared phones across branches stay isolated per branch contact row. | Critical | No |
| **Concurrency & Duplicate-Import Handling** | `PARTIALLY IMPLEMENTED` | `AssignmentEngine.php`, `SpreadsheetImport.php`, `CrmImportController.php` | `crm_assignment_cursors` and batch `idempotency_key` protect against concurrent double-commits, **but** synchronous import holds DB locks/PHP worker for the full file duration and `SpreadsheetImport` ambiguous phone bug breaks duplicate-row isolation. | High | Yes |

---

## 7. Tier 3 Feature-by-Feature Audit

| Feature | Status | Evidence & Code Locations | Notes / Missing / Broken | Severity | Blocks T5–7 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Central Telephony Provider Configuration** | `PARTIALLY IMPLEMENTED` | `config/telephony.php` (`1–64`), `TelephonyManager.php`, `ExotelProvider.php`, `Readiness.php` | Provider (`exotel` vs `fake`), credentials, and test numbers are configured purely via `.env` environment variables; **no Super Admin UI or API** to configure/rotate provider accounts or numbers cleanly (though Readiness checks configuration). | High | Yes |
| **Shared Provider Account Controls** | `PARTIALLY IMPLEMENTED` | `config/telephony.php`, `TelephonyController.php` (`185–198`), `TelephonyManager.php` (`30`) | Branches have zero independent provider credentials. **Issue:** `TelephonyManager::simulationAllowed()` (`30`) returns `true` whenever `providerKey() === 'fake'` regardless of environment (allowing non-admin employees to inject fake `POST /telephony/calls/{id}/events` if `TELEPHONY_PROVIDER=fake` is left set), and `inbox()` lacks org scoping. | High | Yes |
| **Central Incoming Virtual Number** | `NOT IMPLEMENTED` | `config/telephony.php` (`54–63`), `ExotelProvider.php` (`25–30`), `HACKATHON-ALIGNMENT-ANALYSIS.md` (`104`) | `EXOTEL_TEST_NUMBERS` takes comma-separated numbers without distinguishing 1 incoming vs 1 outgoing number or enforcing a strict 2-number cap, and there is no live inbound webhook handler bound to an incoming virtual number. | High | Yes |
| **Central Outgoing Caller Identity** | `PARTIALLY IMPLEMENTED` | `ExotelProvider.php` (`25–30`), `CallService.php` | Outbound click-to-call uses `$numbers[0]` from `EXOTEL_TEST_NUMBERS` as `CallerId`; works statically via `.env`, lacks admin selection/validation UI for dedicated outgoing DID. | Medium | No |
| **Employee Extension Mapping** | `PARTIALLY IMPLEMENTED` | `EmployeeLifecycle.php`, `CallService.php`, `TelephonyController.php` | Employees/team leaders get unique non-reused extensions and set their own calling endpoint (`phone` or `sip`), **but** `super_admin` and `branch_admin` lack extensions (`null`). | Low | No |
| **Outbound Calling (Provider-Bridged Click-to-Call)** | `IMPLEMENTED BUT NOT VERIFIED` | `CallService.php` (`1–783`), `ExotelProvider.php`, `FakeTelephonyProvider.php`, `TelephonyController.php`, `web/src/components/telephony.tsx`, `TelephonyOutboundTest.php` | Preserves provider-bridged architecture (`Calls/connect.json` bridges employee endpoint to destination via Exotel; Fake provider supports deterministic simulation). Live Exotel API blocked externally; local PHPUnit unexecuted; E2E spec `calling-ui.spec.ts` has broken selectors. | High | No |
| **Inbound Calling** | `NOT IMPLEMENTED` | `api/routes/api.php`, `CallLifecycleService.php` (`363–385`), `FakeProvider.php` (`1–41`) | **Zero live HTTP inbound webhook or session-creation path exists.** `FakeProvider` runs only via CLI `artisan phase0:fake-proof` against `fixture_customers`. `CallLifecycleService::findSessionForEvent()` (`363–385`) quarantines any provider event lacking an existing outbound `call_sessions` row. | Critical | Yes |
| **Call Routing (Ambiguous / Known / Unknown / Offboarded / Outage)** | `PARTIALLY IMPLEMENTED` | `FakeProvider.php` (`7–41`), `2026_01_11_000000_create_telephony_core.php` (`241, 258`) | Reference logic exists **only** in CLI `FakeProvider.php` querying `fixture_customers`; `routing_schedules` and `routing_holidays` tables exist in migrations with **zero controllers, services, APIs, or UI**. Live IVR/branch-queue/transfer execution is absent. | Critical | Yes |
| **Provider Event Processing** | `PARTIALLY IMPLEMENTED` | `TelephonyWebhookController.php`, `ProcessProviderEvent.php`, `CallLifecycleService.php` | Webhook ingests to `provider_event_inbox`, dispatches queued `ProcessProviderEvent`, normalizes states (`requested -> ringing -> connected -> terminal`). **Only handles events for pre-existing outbound sessions**; `transferred` event type updates `call_legs` in Fake provider only (no live transfer flow). | High | Yes |
| **Event Reconciliation & Duplicate Event Handling** | `IMPLEMENTED BUT NOT VERIFIED` | `CallLifecycleService.php`, `ReconcileStaleCalls.php`, `ExotelProvider.php`, `TelephonyCoreTest.php` | `provider_event_inbox` enforces idempotency per `(provider, provider_event_id)`; `telephony:reconcile` polls `Calls/{Sid}.json` for stale active calls every minute. | Medium | No |
| **Call State Tracking** | `IMPLEMENTED BUT NOT VERIFIED` | `CallLifecycleService.php`, `web/src/components/telephony.tsx` | Monotonic transition guard prevents out-of-order regressions; UI polls active calls every 3 seconds (`telephony.tsx`) — no WebSockets/Reverb. | Low | No |
| **Call History** | `PARTIALLY IMPLEMENTED` | `TelephonyController.php`, `CallService.php`, `CrmController.php`, `web/src/components/telephony.tsx` | Workspace shows scoped call list, **but** `CrmController::lead()` does not surface `call_sessions` in the lead profile timeline, and no inbound call records exist yet. | Medium | No |
| **Missed-Call Handling** | `PARTIALLY IMPLEMENTED` | `CallLifecycleService.php`, `TaskService.php`, `fixtures/fake-events.json` | When an existing call enters missed/no-answer terminal state, `TaskService` creates a callback task (`missed_call_callback`). **Fails for real inbound missed calls** because inbound webhook routing never creates a `call_session`. | High | Yes |
| **Recording Processing & Storage** | `NOT IMPLEMENTED` | `CallService.php` (`318`), `CallLifecycleService.php`, `2026_01_11_000000_create_telephony_core.php` (`188`) | `CallService.php` line 318 hardcodes `'record' => false` (`recording_eligible => false`). `call_recordings` table and `upsertRecordingRef()` stub exist, **but there is no S3 download/encryption/storage job or retention worker**. | Critical | Yes |
| **Recording Playback Authorization** | `NOT IMPLEMENTED` | `2026_01_11_000000_create_telephony_core.php` (`212`), `api/routes/api.php`, `CallService.php` | Employees are blocked from recording hints by omission, **but `recording_access_logs` has zero controller/API/UI** and authorized admins (Super Admin / Branch Admin) cannot play or audit recordings at all. | Critical | Yes |
| **Durable Call Dispositions** | `PARTIALLY IMPLEMENTED` | `DispositionService.php`, `CallAdmissionPolicy.php`, `web/src/components/telephony.tsx` | Terminal call creates a `pending` disposition, blocks the employee's next outbound call until saved, supports supervisor overrides (`team_leader`/`branch_admin`/`super_admin`) with mandatory reason, and triggers CRM stage/follow-up task creation. **Gap:** Form appears only inline inside Calling workspace tab (`telephony.tsx`), not as a global blocking modal across other workspace views. | Medium | No |
| **Outbound Admission & Cost Limits** | `IMPLEMENTED BUT NOT VERIFIED` | `CallAdmissionPolicy.php` (`1–314`), `TelephonyOutboundTest.php` | Enforces active employee, configured endpoint, no pending disposition, DND/erasure checks, opt-in consent, and per-employee/branch/org daily & active-call quotas inside DB transaction (`call_admissions`). | High | No |
| **Provider Failure Handling** | `PARTIALLY IMPLEMENTED` | `CallService.php`, `ExotelProvider.php`, `CallLifecycleService.php` | Handles HTTP dispatch errors, webhook verification failures (`ExotelProvider::verifyWebhook()` has staging bypass bug — see Security), and stale-call reconciliation. Cannot mark outage-routed inbound fallback via HTTP webhook because inbound routing is missing. | High | Yes |
| **Usage Collection** | `NOT IMPLEMENTED` | `api/routes/api.php`, `api/app/Telephony/*` | `call_sessions` records duration seconds (`duration_seconds`), **but there is zero provider usage/billing/cost/balance aggregation service, API, or report**. | High | Yes |

---

## 8. Tier 4 Feature-by-Feature Audit

| Feature | Status | Evidence & Code Locations | Notes / Missing / Broken | Severity | Blocks T5–7 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Follow-up Lists** | `IMPLEMENTED BUT NOT VERIFIED` | `WorkflowController.php`, `TaskWorkflow.php` (`1–193`), `web/src/components/workflows.tsx`, `WorkflowTasksTest.php` | Scoped follow-up/callback task queues (due today, overdue, upcoming, all, complete, snooze, reassign). Note: imported leads bypass `syncLead()`, so imported leads omit follow-up tasks unless triggered manually. | High | No |
| **Notification Inbox** | `PARTIALLY IMPLEMENTED` | `NotificationController.php`, `NotificationService.php` (`1–534`), `web/src/components/notifications.tsx`, `WorkflowAutomationTest.php` | Supports inbox listing, unread count, mark read, acknowledge, snooze, cancel, and org-wide direct messages/threads. **Bug:** `NotificationService::acknowledge()` (`364`) restricts status to `['delivered', 'read']`, causing HTTP 404 when a supervisor/user tries to acknowledge an `'escalated'` notification; `cancel()` (`368`) & `cancelByOverride()` (`380`) discard `$reason`. | Medium | No |
| **Reminder Schedules** | `PARTIALLY IMPLEMENTED` | `ScheduleController.php` (`54`), `ScheduleService.php` (`1–456`), `DeliverDueSchedules.php`, `DeliverTaskReminders.php`, `web/src/components/schedules.tsx` | One-time, daily, weekly, monthly schedules + task reminder jobs (`workforce:deliver-schedules`, `workforce:deliver-task-reminders`). **Gap:** `ScheduleController.php` line 54 blocks `'cron'` recurrence type; `schedules.tsx` line 127 converts `starts_at` via browser `new Date(...).toISOString()` instead of org timezone. | Medium | No |
| **Retry Policies** | `PARTIALLY IMPLEMENTED` | `RetryPolicy.php` (`1–97`), `ProcessNotificationRetries.php` (`24–30`), `FcmService.php` | `RetryPolicy` computes exponential backoff (`max_attempts` = 3/5), **but `ProcessNotificationRetries.php` lines 24–30 only query `notifications.status = 'failed'`, which is never written anywhere** (inbox notifications insert as `'delivered'`; FCM failures write only to `delivery_logs`). Thus notification retries are effectively dead code for inbox & FCM. | High | Yes |
| **Calendar & SLA Views** | `IMPLEMENTED BUT NOT VERIFIED` | `ScheduleController.php`, `ScheduleService.php` (`174`), `WorkflowController.php`, `web/src/components/schedules.tsx`, `workflows.tsx` | 14-day/custom calendar range occurrence expansion + SLA health metrics (`on_track`, `at_risk`, `overdue`) + release-proof readiness view. Risk: check `calendarEvents` occurrence timestamp matching (`line 174`) under sub-second MySQL differences during integration runs. | Medium | No |
| **Supervisor Escalations** | `PARTIALLY IMPLEMENTED` | `EscalationEngine.php` (`60–75, 210`), `ProcessEscalations.php`, `WorkflowAutomationTest.php` | **Major Scope Gap:** `EscalationEngine::getEscalationRules()` (`60–75`) filters ONLY `related_type === 'schedule'` notifications — **overdue CRM follow-up tasks (`lead_follow_up`, `follow_up`, `missed_call_callback`) are NEVER auto-escalated to supervisors!** Additionally, `findEmployeeByRole()` (`210`) arbitrarily picks `first()` without excluding the offending recipient or matching team hierarchy accurately. | High | Yes |
| **Branch Overrides** | `IMPLEMENTED BUT NOT VERIFIED` | `TaskPolicy.php` (`1–73`), `WorkflowController.php`, `ScheduleService.php`, `NotificationService.php` (`380`) | Per-branch `workflow_task_policies` overrides (due hours, reminder lead minutes, SLA thresholds, escalation targets) + schedule/notification branch overrides coded; `cancelByOverride()` drops reason text. | Low | No |
| **Assignment Rules** | `PARTIALLY IMPLEMENTED` | `AssignmentEngine.php`, `TaskWorkflow.php` | Lead assignment/reassignment reassigns open tasks via `TaskWorkflow::reassignLeadTasks()`, while persistent round-robin handles lead intake. **Not automated on CSV/XLSX imports** (`SpreadsheetImport.php`). | High | Yes |
| **Durable Escalation Events** | `PARTIALLY IMPLEMENTED` | `EscalationEngine.php`, `2026_01_10_000000_create_notifications_and_schedules.php` | Schedule escalations insert escalation records, notify target supervisor, and log `workforce_events`, **but** task SLA escalations are missing. | High | Yes |
| **Delivery Monitoring** | `IMPLEMENTED BUT NOT VERIFIED` | `DeliveryOperations.php`, `FcmService.php`, `WorkerStatus.php`, `Tier4Proof.php`, `web/src/components/delivery-operations.tsx` | Tracks `fcm_device_tokens`, `delivery_logs`, per-worker heartbeats (`workflow_worker_status`), retry recovery actions, and `workforce:tier4-proof` run history. | Medium | No |
| **Due, Overdue, Completed & Reassigned Task Handling** | `IMPLEMENTED BUT NOT VERIFIED` | `TaskWorkflow.php`, `WorkflowController.php`, `WorkflowTasksTest.php` | Explicit state transitions, optimistic `lock_version`, and reassignment cascade implemented; tests unexecuted here. | High | No |
| **Worker Retry Behavior** | `PARTIALLY IMPLEMENTED` | `ProcessNotificationRetries.php` (`24–30`), `RetryPolicy.php`, `DeliverDueSchedules.php`, `DeliverTaskReminders.php` | Queue jobs & cron commands (`schedule:work`) support idempotent re-runs (`WorkerStatus::record()`), **but** retry backoff pipeline in `ProcessNotificationRetries` misses `'failed'` delivery logs (`delivery_logs` rows vs `notifications.status`). | High | Yes |
| **Time Zone Boundary Handling** | `PARTIALLY IMPLEMENTED` | `ScheduleService.php`, `BusinessTimezone.php`, `WorkflowAutomationTest.php` (`316, 418`), `web/src/components/schedules.tsx` (`127`) | Backend `ScheduleService::nextOccurrence()` uses `$timezone` (`CarbonImmutable` DST-safe wall-clock arithmetic covered in `WorkflowAutomationTest.php`). **Frontend bug:** `schedules.tsx` line 127 parses `<input type="datetime-local">` using browser local `new Date(text("starts_at")).toISOString()`, misaligning schedule timestamps when browser timezone differs from organization timezone (`Asia/Kolkata`, `America/New_York`, etc.). | Medium | No |

---

## 9. Frontend Verification Results

| Check | Intended Command | Actual Outcome | Evidence / Blockers |
| :--- | :--- | :--- | :--- |
| **Frontend Install State** | `Test-Path web/node_modules` | **`False`** (not installed) | Installing packages is forbidden during audit. |
| **Frontend Lint** | `pnpm --dir web lint` | **NOT RUN (`BLOCKED`)** | `pnpm` not on PATH; `web/node_modules` absent (`eslint` unavailable). |
| **Frontend Typecheck** | `pnpm --dir web typecheck` (`tsc --noEmit`) | **NOT RUN (`BLOCKED`)** | `web/node_modules` absent (`typescript` / Next types unavailable). |
| **Frontend Build** | `pnpm --dir web build` | **NOT RUN (`BLOCKED`)** | `web/node_modules` absent (`next build` unavailable). |
| **Frontend Unit Tests** | N/A | **NO UNIT TEST SUITE CONFIGURED** | `web/package.json` (`1–38`) defines scripts `dev`, `build`, `start`, `lint`, `typecheck`, `openapi:generate`, `test:e2e`; zero unit test framework (Jest/Vitest) present. |
| **Frontend E2E Browser Tests** | `pnpm --dir web test:e2e` | **NOT RUN (`BLOCKED`) + STATIC DEFECT IN `calling-ui.spec.ts`** | `web/node_modules`, Playwright browsers, and running stack unavailable. **Static failure found:** `web/e2e/calling-ui.spec.ts` (`lines 30, 33, 36`) queries `getByRole("radio", { name: "An existing lead" })`, `getByRole("radio", { name: "A phone number" })`, and `getByRole("textbox", { name: "Phone number" })`, whereas `web/src/components/telephony.tsx` (`lines 450–465, 530`) renders segmented `<button>` controls (`"Phone number"`, `"Existing lead"`) and label `"Friend or customer phone number"`. `calling-ui.spec.ts` will fail against current UI. |
| **Contract / Preview Coverage** | Inspection of `api.ts` vs `openapi.yaml` & `pages-preview.ts` | **DRIFT FOUND** | `contracts/openapi.yaml` omits `/api/v1/telephony/inbox`, `/api/v1/telephony/reconcile`, `DELETE /api/v1/telephony/calls/{id}`, `/api/v1/telephony/webhooks/{provider}`, and **all** `/api/v1/notifications*` & `/api/v1/schedules*` endpoints (`web/src/lib/api.ts` `54–215` hand-writes types). `web/src/lib/pages-preview.ts` (`27–32`) stubs only Tier 1 and partial Tier 2 (`crm.intake`), leaving Tier 3 & Tier 4 broken in `NEXT_PUBLIC_PAGES_PREVIEW` demo mode. |

---

## 10. Backend Verification Results

| Check | Intended Command | Actual Outcome | Evidence / Blockers |
| :--- | :--- | :--- | :--- |
| **PHP / Composer State** | `php -v; composer -V; Test-Path api/vendor` | **Unavailable (`api/vendor` = `False`)** | `php` and `composer` binaries not on PATH; `vendor/` absent. |
| **Backend Tests (PHPUnit)** | `php artisan test` / `phpunit` | **NOT RUN (`BLOCKED`)** | Cannot run 14 feature test files (`IdentityWorkforceTest`, `OrganizationWorkspaceTest`, `RevocationGovernanceTest`, `FirebaseOnboardingTest`, `BranchCrmTest`, `CrmCatalogTest`, `Tier2OperationsTest`, `TelephonyCoreTest`, `TelephonyOutboundTest`, `ReadinessTest`, `WorkflowAutomationTest`, `WorkflowTasksTest`, `FcmMessagingTest`, `WorkspaceTest`). |
| **Backend Code Style (Pint)** | `composer run lint` (`pint --test`) | **NOT RUN (`BLOCKED`)** | `vendor/bin/pint` absent. |
| **Backend Static Analysis** | PHPStan / Psalm | **NOT CONFIGURED** | `api/composer.json` (`1–65`) includes `laravel/pint`, `phpunit/phpunit`, `mockery/mockery`; no PHPStan or Psalm installed or configured. |
| **Route Inspection** | Static audit of `api/routes/*.php` | **COMPLETED STATICALLY** | Verified routes in `api/routes/api.php` (`1–182`), `api/routes/web.php` (`1–14`), `api/routes/console.php` (`1–105`), `api/routes/workforce.php` (`1–111`). (`artisan route:list` unrunnable without PHP/`vendor/`). |
| **Queue & Scheduler Inspection** | Static audit of `queue.php` & `console.php` | **COMPLETED STATICALLY** | Redis queue + `worker` container (`queue:work`) + `scheduler` container (`schedule:work`) configured in `compose.yaml`. Five scheduled jobs registered in `api/routes/console.php`: `ReconcileStaleCalls`, `ProcessNotificationRetries`, `DeliverDueSchedules`, `DeliverTaskReminders`, `ProcessEscalations`. |

---

## 11. Database and Migration Verification

- **Live DB / Migration Execution (`artisan migrate:status`):** **NOT RUN (`BLOCKED`)** — PHP, `api/vendor`, MySQL, and SQLite DB file are unavailable.
- **Static Migration Inventory (`22` migration files inspected):**
  1. `0001_01_01_000000`–`000002`: Laravel `users`, `password_reset_tokens`, `sessions`, `cache`, `jobs`
  2. `2026_01_01_000000`: `organizations`, `branches`, `teams`, `employees`, `fixture_customers`
  3. `2026_01_02_000000`: `users.session_version` , `employee_invitations`, `extension_reservations`, employee lifecycle columns
  4. `2026_01_03_000000`: `workforce_events`, `privileged_audit_logs`
  5. `2026_01_04_000000`: `departments`, `employee_memberships`, structural lock versions
  6. `2026_01_05_000000`: `crm_phone_index`, `crm_contacts`, `crm_leads`, `crm_lead_events`
  7. `2026_01_06_000000`: `crm_catalog`
  8. `2026_01_07_000000`: `users.firebase_uid` binding
  9. `2026_01_08_000000`: `crm_import_batches`, `crm_import_rows`, `crm_assignments`, `crm_assignment_cursors`, `crm_privacy_requests`, `crm_lead_references`
  10. `2026_01_09_000000`: `readiness_runs`, `release_approvals`
  11. `2026_01_10_000000`: `notifications`, `schedules`, `tasks` (with escalation/schedule columns)
  12. `2026_01_11_000000`: `call_sessions`, `call_legs`, `call_recordings`, `recording_access_logs`, `employee_availability`, `routing_schedules`, `routing_holidays`, `provider_event_inbox`
  13. `2026_01_12_000000`: `call_admissions`, `call_dispositions`, `call_sessions` outbound/audit extensions
  14. `2026_12_10_000000`–`000006`: structure details, schedule delivery tracking, timezone backfill, `workflow_task_policies`, `workflow_worker_status`, `tier4_proof_runs`, `fcm_device_tokens` & `delivery_logs` / messaging extensions.
- **Schema / Constraint Observations:**
  - **Unused Migrated Tables (Schema-Code Drift):** `employee_availability` (`2026_01_11_000000` line 227), `routing_schedules` (`241`), `routing_holidays` (`258`), `call_recordings` (`188`), and `recording_access_logs` (`212`) are created in migrations with zero active CRUD/playback endpoints or UI.
  - **Missing Tenant Column on `provider_event_inbox`:** Table omits `organization_id`, causing `CallService::inbox()` (`619–626`) to leak events across organizations.
  - **SQLite vs MySQL Migration Compatibility Risk:** `2026_12_10_000002_backfill_schedule_timezones.php` and enum/FK alterations could only be verified statically; MySQL 8.4 DDL/timestamp microsecond behavior remains unverified until executed in Docker Compose.
  - **Delete FK Mismatch:** `OrganizationController.php` (`133–142`) fails to check 14 FK tables before `DELETE` on `branches` and 6 FK tables before `DELETE` on `teams`, risking unhandled `QueryException` 500 errors in MySQL and SQLite (`foreign_key_constraints=true`).

---

## 12. Security and Access-Control Findings

| # | Finding | Severity | Location | Details |
| :--- | :--- | :--- | :--- | :--- |
| **SEC-01** | **Exotel Webhook Authentication Bypass in Non-Production (`staging`)** | **Critical** | `api/app/Telephony/ExotelProvider.php` (`164–187`) | `verifyWebhook()` allows requests through when `TELEPHONY_WEBHOOK_SECRET` and `EXOTEL_WEBHOOK_IPS` are both unset as long as `! app()->isProduction()` (e.g., `APP_ENV=staging` or `local`), and only checks `AccountSid` if the attacker includes `AccountSid` in the payload. Anyone reaching `/api/v1/telephony/webhooks/exotel` in staging can forge arbitrary call state transitions or flood `provider_event_inbox`. |
| **SEC-02** | **Cross-Tenant Provider Event Inbox Exposure** | **Critical** | `api/app/Telephony/CallService.php` (`619–626`), `api/database/migrations/2026_01_11_000000_create_telephony_core.php` | `CallService::inbox()` queries `provider_event_inbox` without any `organization_id` filter (`provider_event_inbox` lacks an `organization_id` column). Any organization's `governance.manage` user can read quarantined raw provider webhook payloads belonging to other tenants. |
| **SEC-03** | **Production/Staging Event Injection via `simulationAllowed()`** | **High** | `api/app/Telephony/TelephonyManager.php` (`30`) | `simulationAllowed()` returns `true` whenever `providerKey() === 'fake'` regardless of `APP_ENV` or admin role. If `TELEPHONY_PROVIDER=fake` is accidentally configured in staging/prod, any `telephony.read` employee can invoke `POST /api/v1/telephony/calls/{id}/events` to forge call states/durations. |
| **SEC-04** | **Incomplete Spreadsheet Formula Injection Sanitization on Import** | **High** | `api/app/Crm/SpreadsheetImport.php` (`234–235`) vs `ImportErrorExport.php` (`9`) | `SpreadsheetImport.php` only rejects cells matching `/^[=@]/`, whereas CSV/Excel formula injection triggers on `+`, `-`, `\t`, and `\r` as well (consistent with `ImportErrorExport.php`). Malicious formulas in imported leads/notes remain stored unneutralized. |
| **SEC-05** | **Incomplete Privacy Erasure Retains Encrypted & Unencrypted PII** | **High** | `api/app/Crm/PrivacyCases.php` (`160–166`) | Erasing a contact sets `crm_contacts.name = 'Erased contact'` and `erased_at`, **leaving** encrypted phone numbers in `crm_contacts.encrypted_phone`, `crm_import_rows.encrypted_phone` & `payload`, `crm_privacy_requests.subject_name`, `call_sessions.encrypted_destination`, and `call_recordings`, failing GDPR/DPDP erasure semantics. |
| **SEC-06** | **Manual Dial Permission Granted to All Roles by Default** | **Medium** | `api/app/Identity/WorkforceAccess.php` (`68, 80`), `api/config/telephony.php` (`18`) | All 4 roles receive `telephony.manual_dial` automatically (`TELEPHONY_ALLOW_MANUAL_DIAL` defaults to `true`), bypassing least-privilege intent until explicitly restricted. |
| **SEC-07** | **Legacy Password Reset Query/Hash Leakage & Dual Auth Surface** | **Medium** | `api/app/Identity/FirebaseIdentity.php`, `api/app/Notifications/AccountLink.php` (`39`), `web/src/app/forgot-password/page.tsx` (`5`) | Token URLs use URL fragment `#token=...` (good: avoids server Referer/logs), but `FirebaseIdentity` skips local Firebase RS256 JWT signature verification in favor of outbound HTTP `accounts:lookup` (dependent on Google availability & network egress), and dual legacy/Firebase routes increase auth test surface. |
| **SEC-08** | **Positive Controls Verified (Static)** | Info | `WorkforceAccess.php`, `RequireIdentitySession.php`, `ImportErrorExport.php`, `ContactPhones.php`, `CallService.php` (`presentSession`) | Cross-org/branch/team CRM and workforce queries are properly scoped; `ImportErrorExport` escapes `= + - @ \t \r`; employees cannot inspect recording hints; `session_version` + cache key + SSE stream revoke offboarded users; phone index uses keyed HMAC per org; logs inspected avoid plaintext phone logging. |

---

## 13. Missing Features (`NOT IMPLEMENTED`)

1. **Live Inbound Call Webhook, Caller Lookup & Routing Execution (Tier 3):** No HTTP webhook/Passthru endpoint creates inbound `call_sessions`, resolves `ContactPhones`, plays branch-disambiguation IVR, routes to assigned/extension agents, handles missed inbound calls into callback tasks, or falls back on outage. (`FakeProvider.php` is CLI-only on `fixture_customers`).
2. **Employee Availability API & UI (Tier 1 / Tier 3):** `employee_availability` table exists (`2026_01_11_000000`), but zero endpoints or UI exist for `Available`, `On call`, `Wrap-up`, `Break`, `Offline`.
3. **Routing Schedules & Holidays Management API & UI (Tier 3):** `routing_schedules` and `routing_holidays` tables exist (`2026_01_11_000000`), with zero endpoints or UI.
4. **Call Recording Capture, S3 Storage & Retention Worker (Tier 3):** `CallService.php` (`318`) passes `'record' => false`; zero download/S3 encryption/storage jobs exist.
5. **Authorized Recording Playback API & Audit UI (Tier 3):** `recording_access_logs` table exists (`2026_01_11_000000`), with zero endpoints/signed-URL playback/audit UI.
6. **Telephony Usage, Cost & Balance Collection (Tier 3):** No provider cost/usage collection or reporting exists.
7. **CRM Lead Search & Multi-Criteria Filtering API/UI (Tier 2):** No `GET /crm/leads` paginated list/filter endpoint exists (`CrmController::contacts()` searches `name` only).
8. **General CRM Lead/Customer Exports & `crm.export` Permission (Tier 2):** Only import error CSV export exists; no lead/customer CSV/XLSX/PDF export or export permission exists.
9. **Live Call Transfer Flow (Tier 3):** `call_legs` schema has `transfer_order`, and `FakeTelephonyProvider` accepts a `transferred` string, but no API endpoint, UI control, or Exotel transfer call exists.

*(Note: Outside Tiers 1–4 deliverables but noted in repo `HACKATHON-ALIGNMENT-ANALYSIS.md`: Flutter mobile apps, Sanctum `HasApiTokens` Bearer auth, Laravel Reverb WebSockets, and Analytics PDF/XLSX reporting are also absent and expected in later phases/workstreams.)*

---

## 14. Incomplete Features (`PARTIALLY IMPLEMENTED`)

1. **Organization Branch/Team Deletion Guards** (`OrganizationController.php` `133–142`) — Missing 14 branch FK tables & 6 team FK tables -> 500 SQL errors instead of 409 `STRUCTURE_IN_USE`.
2. **Lead Import Workflow & Validation** (`SpreadsheetImport.php` `234–235, 367–387`) — Synchronous HTTP import; skips `TaskWorkflow::syncLead()` and `AssignmentEngine::autoOwner()`; misses `+`, `-`, `\t`, `\r` formula sanitization.
3. **Privacy Erasure Workflow** (`PrivacyCases.php` `160–166`) — Anonymizes `crm_contacts.name` only; leaves encrypted phones, import payloads, privacy subject name, call destinations, and recordings.
4. **CRM Assignment Idempotency & Offboarding Actor** (`AssignmentEngine.php` `65–69, 96–100, 175`) — Replay returns `0` without payload match check; offboarding timeline writes `'Administrator'` because `lockActor()` lacks `name`.
5. **Lead Profile Call History Merge** (`CrmController.php`) — Lead timeline excludes `call_sessions`.
6. **Supervisor Task Escalations & Notification Acknowledgment** (`EscalationEngine.php` `60–75, 210`, `NotificationService.php` `364, 368, 380`) — Escalation rules ignore CRM/callback `tasks` (schedules only); `findEmployeeByRole()` picks first match without excluding sender; `'escalated'` notifications cannot be acknowledged (404); cancel drops `$reason`.
7. **Notification Retry Pipeline** (`ProcessNotificationRetries.php` `24–30`) — Queries `notifications.status = 'failed'`, which is never set on inbox or FCM failures.
8. **Schedule Cron & Frontend Timezone Input** (`ScheduleController.php` `54`, `web/src/components/schedules.tsx` `127`) — Rejects `'cron'`; UI converts `datetime-local` in browser TZ rather than org TZ.
9. **Super Admin Telephony Configuration & Virtual Number Policy** (`config/telephony.php`, `ExotelProvider.php`) — `.env`-only config; does not enforce 2-number rule (1 incoming + 1 outgoing).
10. **Extension Allocation Policy** (`EmployeeLifecycle.php`) — Leaves `super_admin` and `branch_admin` with `extension = null`.
11. **Global Post-Call Disposition Enforcement UI** (`web/src/components/telephony.tsx`) — Inline form only inside Calling tab rather than global modal across workspace.
12. **Webhook Security & Provider Simulation Guard** (`ExotelProvider.php` `164–187`, `TelephonyManager.php` `30`) — Staging auth bypass & unguarded `simulationAllowed()`.
13. **OpenAPI Specification & Pages Demo Preview Drift** (`contracts/openapi.yaml`, `web/src/lib/pages-preview.ts`) — Missing Tier 3 extras & all Tier 4 endpoints/preview stubs.
14. **Role Manual Dial Capability** (`WorkforceAccess.php` `68, 80`) — Enabled for all 4 roles by default.

---

## 15. Broken Features (`FAILED`)

1. **Same-Branch Ambiguous Phone Import Creates Duplicate Contacts (`SpreadsheetImport.php` lines 288–350)**
   - **Defect:** Line 288 executes `if ($errors !== []) { return ['status' => 'rejected', ...]; }`. Later, lines 298–305 query same-branch contacts by `phone_index_id`; if the phone matches a contact with a different name, line 304 appends `'This phone matches a different contact in this branch. Open the enquiry manually to choose the person.'` to `$errors`. However, **no check runs on `$errors` after line 305**, so execution falls through to line 345 and returns `['status' => 'accepted', 'errors' => [], 'contact_id' => null]`, silently creating a duplicate contact instead of blocking/`review`.
2. **Playwright Calling UI E2E Spec (`web/e2e/calling-ui.spec.ts` lines 30, 33, 36)**
   - **Defect:** Spec asserts `getByRole("radio", { name: "An existing lead" })`, `getByRole("radio", { name: "A phone number" })`, and `getByRole("textbox", { name: "Phone number" })`, which no longer exist in `web/src/components/telephony.tsx` (`lines 450–465, 530` render `<button>` toggles `"Phone number"` / `"Existing lead"` and textbox `"Friend or customer phone number"`).

---

## 16. Features Blocked by Missing External Dependencies (`BLOCKED` / `IMPLEMENTED BUT NOT VERIFIED`)

1. **All PHPUnit Backend Suites (14 Test Files):** Blocked in this environment by absence of `php`, `composer`, `api/vendor/`, MySQL 8.4, Redis 8.6, and Docker Engine daemon access.
2. **All Frontend Lint / Typecheck / Build / Playwright E2E:** Blocked in this environment by absence of `pnpm`, `web/node_modules/`, and running stack/browser binaries.
3. **Firebase Authentication & Firestore Onboarding (`BLOCKED` externally):** Requires live Firebase project `my-connect-63690` authorized domains (`FIX_FIREBASE_AUTH.md`), Firestore database enabled (`FIX_FIREBASE_FIRESTORE.md`), and outbound HTTPS to `identitytoolkit.googleapis.com`.
4. **Live Exotel Telephony Calling, Webhooks & Reconciliation (`BLOCKED` externally):** Requires live `EXOTEL_ACCOUNT_SID`, `EXOTEL_API_KEY`, `EXOTEL_API_TOKEN`, `EXOTEL_SUBDOMAIN`, `EXOTEL_APP_ID`, `EXOTEL_TEST_NUMBERS`, `TELEPHONY_WEBHOOK_SECRET`, and public webhook reachability.
5. **FCM Push Notification Delivery (`BLOCKED` externally):** Requires `FIREBASE_PROJECT_ID` and service account credentials (`FIREBASE_CLIENT_EMAIL` / `FIREBASE_PRIVATE_KEY` or JSON) plus browser push permission & `oauth2.googleapis.com` / `fcm.googleapis.com` egress.
6. **Transactional Email (`BrevoTransport`) & S3 Readiness (`Readiness.php`):** Requires live `BREVO_API_KEY` and S3 endpoint/SeaweedFS credentials outside CI/Docker.

---

## 17. Existing Test Coverage and Gaps

### Existing Tests Observed
- **Backend (`api/tests/Feature/` — 14 files, none executable in current env):**
  - Tier 1: `WorkspaceTest.php`, `IdentityWorkforceTest.php`, `OrganizationWorkspaceTest.php`, `RevocationGovernanceTest.php`, `FirebaseOnboardingTest.php`
  - Tier 2: `BranchCrmTest.php`, `CrmCatalogTest.php`, `Tier2OperationsTest.php`
  - Tier 3 & Readiness: `TelephonyCoreTest.php`, `TelephonyOutboundTest.php`, `ReadinessTest.php`
  - Tier 4: `WorkflowAutomationTest.php`, `WorkflowTasksTest.php`, `FcmMessagingTest.php`
- **Frontend E2E (`web/e2e/` — 3 specs, none executable in current env):** `tier1.spec.ts`, `workspace.spec.ts`, `calling-ui.spec.ts` (broken selectors).
- **Frontend Unit Tests:** None.

### Critical Test Gaps
1. **No ambiguous-phone different-name import test** catching `SpreadsheetImport.php` lines 288–350.
2. **No branch/team deletion FK test** exercising deletion after Tier 2–4 records (`crm_import_batches`, `call_sessions`, `tasks`, etc.) exist.
3. **No staging webhook auth test** verifying unauthenticated Exotel webhook rejection when `APP_ENV=staging` and no secret/IP is configured.
4. **No multi-tenant `provider_event_inbox` isolation test** across two organizations.
5. **No Tier 4 overdue-task auto-escalation test** (tests only check schedule escalations) or retry test proving `ProcessNotificationRetries` recovers FCM failures.
6. **No privacy erasure verification** asserting import rows, privacy subject names, and call destinations are wiped.
7. **No CI coverage in `.github/workflows/phase0.yml`** running `calling-ui.spec.ts` or CRM/Workflow E2E specs (CI only runs `tier1.spec.ts` & `workspace.spec.ts`), and no PHPStan static analysis.

---

## 18. Exact Commands Executed and Their Outcomes

| Command | Purpose | Outcome |
| :--- | :--- | :--- |
| `git status` | Verify initial clean repository state | Exited 0: `On branch main`, `Your branch is up to date with 'origin/main'. nothing to commit, working tree clean`. |
| `node -v; pnpm -v; php -v; composer -V; docker --version; Test-Path web/node_modules; Test-Path api/vendor` | Inspect local toolchain & dependency presence | Node `v24.13.0`, Docker `29.5.3, build d1c06ef`; `pnpm`, `php`, `composer` not found on PATH; `web/node_modules` = `False`, `api/vendor` = `False`, `api/database/database.sqlite` = `False`. |
| `docker ps -a` | Check whether local Docker containers/engine are accessible | Exited 1: `WARNING: Error loading config file: open C:\Users\Fazmina\.docker\config.json: Access is denied.` and `failed to connect to the docker API at npipe:////./pipe/docker_engine` (Docker daemon unavailable/blocked in sandbox). |
| `Select-String -Path contracts/openapi.yaml -Pattern "^  /"` | Inventory documented OpenAPI paths | Exited 0: Listed 76 paths; confirmed omission of Telephony inbox/reconcile/delete/webhooks and all `/notifications*` & `/schedules*` paths. |
| `Get-ChildItem -Recurse -File -Exclude node_modules,vendor,.git \| ...` | Enumerate exact repository file tree | Exited 0: Returned 291 tracked/workspace files. |
| `@('.env','api\.env','web\.env','web\.env.local','web\.next','api\vendor','web\node_modules','api\database\database.sqlite') \| ForEach-Object { ... }; git log -n 5 --oneline` | Confirm absence of env/build artifacts & inspect recent commits | Exited 0: All 8 local env/build/vendor/DB paths `False`; HEAD `6df3a77` preceded by `223781d`, `7615cc0`, `15e0ab6`, `be4e948`. |
| `git status` *(run after writing report)* | Verify final repository state & no source edits | See Section 8 verification in final audit summary (`TIER_1_TO_4_AUDIT_REPORT.md` untracked only). |

---

## 19. Evidence Index (Key Files, Routes & Code Locations)

- **CI & Infra:** `.github/workflows/phase0.yml` (`1–106`), `compose.yaml` (`1–175`), `compose.override.yaml` (`1–60`), `compose.staging.yaml` (`1–39`), `infra/Caddyfile` (`1–19`), `contracts/openapi.yaml`, `api/Dockerfile` (`1–33`), `web/Dockerfile` (`1–18`)
- **Backend Routes & Bootstrap:** `api/routes/api.php` (`1–182`), `api/routes/console.php` (`1–105`), `api/routes/workforce.php` (`1–111`), `api/routes/web.php` (`1–14`), `api/bootstrap/app.php` (`1–69`), `api/app/Http/Middleware/RequireIdentitySession.php` (`1–47`)
- **Tier 1:** `api/app/Identity/WorkforceAccess.php` (`1–163`, manual dial lines `68, 80`), `OrganizationController.php` (`1–231`, FK guard lines `133–142`), `EmployeeLifecycle.php` (`1–230`), `FirebaseIdentity.php` (`1–79`), `WorkforceStreamController.php` (`1–188`), `IdentityController.php` (`1–177`), `GovernanceController.php` (`1–125`), `api/tests/Feature/WorkspaceTest.php` (`1–89`)
- **Tier 2:** `api/app/Crm/SpreadsheetImport.php` (`1–467`, sanitizer `234–235`, ambiguous phone bug `288–350`, `createLead` `367–387`), `ImportErrorExport.php` (`1–35`, formula check `9`), `PrivacyCases.php` (`1–261`, partial erasure `160–166`), `AssignmentEngine.php` (`1–250`, lines `65–69, 96–100, 175`), `CrmController.php` (`1–231`, search `30`, lead create `127–158`)
- **Tier 3:** `api/app/Telephony/CallService.php` (`1–783`, `'record' => false` line `318`, un-scoped `inbox()` lines `619–626`), `ExotelProvider.php` (`1–347`, `verifyWebhook()` lines `164–187`), `TelephonyManager.php` (`1–32`, `simulationAllowed()` line `30`), `CallLifecycleService.php` (`1–559`, `findSessionForEvent()` lines `363–385`), `CallAdmissionPolicy.php` (`1–314`), `DispositionService.php` (`1–490`), `FakeProvider.php` (`1–41`), `api/database/migrations/2026_01_11_000000_create_telephony_core.php` (unused tables lines `188, 212, 227, 241, 258`)
- **Tier 4:** `api/app/Workflow/EscalationEngine.php` (`1–214`, schedule-only filter `60–75`, `findEmployeeByRole` `210`), `NotificationService.php` (`1–534`, `acknowledge` `364`, `cancel` `368`, `cancelByOverride` `380`), `ProcessNotificationRetries.php` (`1–149`, dead query `24–30`), `ScheduleController.php` (`1–135`, blocks cron line `54`), `ScheduleService.php` (`1–456`, `calendarEvents` `174`), `FcmService.php` (`1–514`), `TaskWorkflow.php` (`1–193`), `DeliveryOperations.php` (`1–111`), `api/tests/Feature/WorkflowAutomationTest.php` (`1–573`, lines `316, 418`)
- **Frontend:** `web/src/lib/api.ts` (`1–706`, Tier 4 types `54–215`), `web/src/lib/pages-preview.ts` (`1–200`, `27–32`), `web/src/components/telephony.tsx` (`450–465, 530`), `web/src/components/schedules.tsx` (`127`), `web/e2e/calling-ui.spec.ts` (`30, 33, 36`)

---

## 20. Prioritized List of Issues

| Priority | Severity | Issue | Location | Blocks T5–7 |
| :--- | :--- | :--- | :--- | :--- |
| **1** | **Critical** | Staging/non-prod Exotel webhook authentication bypass (`APP_ENV=staging`) | `api/app/Telephony/ExotelProvider.php` (`164–187`) | **Yes** |
| **2** | **Critical** | Cross-tenant `provider_event_inbox` data leak in `CallService::inbox()` | `api/app/Telephony/CallService.php` (`619–626`) | **Yes** |
| **3** | **Critical** | Same-branch ambiguous phone import silently creates duplicate contacts | `api/app/Crm/SpreadsheetImport.php` (`288–350`) | **Yes** |
| **4** | **Critical** | Live inbound call webhook, caller lookup, routing, and missed-call intake missing | `api/routes/api.php`, `CallLifecycleService.php` (`363–385`) | **Yes** |
| **5** | **Critical** | Automatic call recording, S3 storage, and admin playback/audit logging missing (`'record' => false`) | `CallService.php` (`318`), `2026_01_11_000000_create_telephony_core.php` (`188, 212`) | **Yes** |
| **6** | **High** | Production/staging event injection risk via `TelephonyManager::simulationAllowed()` | `api/app/Telephony/TelephonyManager.php` (`30`) | **Yes** |
| **7** | **High** | Import cell formula sanitization misses `+`, `-`, `\t`, `\r` | `api/app/Crm/SpreadsheetImport.php` (`234–235`) | **Yes** |
| **8** | **High** | Incomplete GDPR/DPDP erasure retains encrypted phones, import payloads, subject names, call destinations & recordings | `api/app/Crm/PrivacyCases.php` (`160–166`) | **Yes** |
| **9** | **High** | Imported leads skip `TaskWorkflow::syncLead()`, auto-assignment, and queue offloading | `api/app/Crm/SpreadsheetImport.php` (`367–387`) | **Yes** |
| **10** | **High** | Branch & team deletion omits 14 branch / 6 team FK tables -> unhandled 500s | `api/app/Http/Controllers/OrganizationController.php` (`133–142`) | **Yes** |
| **11** | **High** | Tier 4 escalations never trigger on overdue CRM/callback tasks (`related_type === 'schedule'` only) | `api/app/Workflow/EscalationEngine.php` (`60–75, 210`) | **Yes** |
| **12** | **High** | `ProcessNotificationRetries` polls `notifications.status = 'failed'`, which is never set on inbox or FCM failures | `api/app/Jobs/ProcessNotificationRetries.php` (`24–30`) | **Yes** |
| **13** | **High** | Missing CRM lead list/search/filter API (`GET /crm/leads`) and general CRM exports (`crm.export`) | `api/routes/api.php` (`58–87`), `CrmController.php` (`30`) | **Yes** |
| **14** | **High** | Missing Employee Availability (`employee_availability`), Routing Schedules/Holidays (`routing_*`), and Telephony Usage/Admin Settings | `2026_01_11_000000_create_telephony_core.php`, `config/telephony.php` | **Yes** |
| **15** | **High** | All backend PHPUnit, frontend lint/typecheck/build, and Playwright E2E checks unexecuted locally; `calling-ui.spec.ts` broken | `web/e2e/calling-ui.spec.ts` (`30, 33, 36`), local toolchain | **Yes** |
| **16** | **Medium** | `'escalated'` notifications return 404 on acknowledge; `cancel` drops `$reason` | `api/app/Workflow/NotificationService.php` (`364, 368, 380`) | No |
| **17** | **Medium** | `ScheduleController` blocks `'cron'`; `schedules.tsx` uses browser local TZ instead of org TZ | `ScheduleController.php` (`54`), `web/src/components/schedules.tsx` (`127`) | No |
| **18** | **Medium** | All 4 roles receive `telephony.manual_dial` unconditionally | `api/app/Identity/WorkforceAccess.php` (`68, 80`) | No |
| **19** | **Medium** | OpenAPI contract & `pages-preview.ts` omit Telephony extras & all Tier 4 endpoints; lead profile omits `call_sessions` | `contracts/openapi.yaml`, `web/src/lib/pages-preview.ts`, `CrmController.php` | No |
| **20** | **Medium** | Assignment replay omits payload match verification & offboarding timeline logs `'Administrator'` | `api/app/Crm/AssignmentEngine.php` (`65–69, 96–100, 175`) | No |
| **21** | **Low** | `super_admin` & `branch_admin` lack extensions; disposition modal only inline in Calling tab | `EmployeeLifecycle.php`, `web/src/components/telephony.tsx` | No |

### Reproduction & Verification Steps for Key Findings

- **Priority 1 (Exotel Staging Webhook Bypass):** Deploy with `APP_ENV=staging`, leave `TELEPHONY_WEBHOOK_SECRET` and `EXOTEL_WEBHOOK_IPS` unset, then `POST /api/v1/telephony/webhooks/exotel` without signatures or `AccountSid`; `ExotelProvider::verifyWebhook()` (`164–187`) returns `true` and accepts forged events.
- **Priority 2 (Cross-Tenant `provider_event_inbox` Leak):** Insert two organizations (`org-a`, `org-b`), quarantine an unmapped webhook payload belonging to `org-a`, then sign in as `org-b`'s `super_admin` and request `GET /api/v1/telephony/inbox`; `CallService::inbox()` (`619–626`) returns `org-a`'s event row.
- **Priority 3 (Ambiguous Phone Import Duplicate Creation):** Upload a CSV containing an existing branch phone (`crm_contacts.phone_index_id`) paired with a *different* contact `name`, commit the batch via `POST /api/v1/crm/imports`, and inspect `SpreadsheetImport.php` (`288–350`); despite adding an error at line 304, the row finishes as `accepted` with `contact_id = null`.
- **Priority 4–5 (Missing Inbound Routing & Recording Playback):** Search `api/routes/api.php` for webhook routing/recording playback routes and inspect `CallService.php` (`318`: `'record' => false`) alongside `CallLifecycleService::findSessionForEvent()` (`363–385`); inbound webhooks quarantine instead of routing, and recordings are never requested or fetched to S3.
- **Priority 6 (`simulationAllowed()` Guard):** Configure `TELEPHONY_PROVIDER=fake` in staging, authenticate as an `employee`, and send `POST /api/v1/telephony/calls/{id}/events`; `TelephonyManager::simulationAllowed()` (`30`) returns `true` unconditionally when `providerKey() === 'fake'`.
- **Priority 7 (Import Formula Sanitization):** Submit a CSV import containing cells prefixed with `+1+1`, `-2`, `\t=cmd`, or `\r=cmd`; `SpreadsheetImport.php` (`234–235`) accepts them because its regex only checks `/^[=@]/`.
- **Priority 8 (Incomplete Privacy Erasure):** Complete a privacy erasure request via `PrivacyCases::resolve()` (`160–166`) and query `crm_contacts.encrypted_phone`, `crm_import_rows.payload`, `crm_privacy_requests.subject_name`, and `call_sessions.encrypted_destination`; all retain original data.
- **Priority 9 (Imported Leads Skip Workflow & Assignment):** Commit an unassigned CSV lead via `POST /api/v1/crm/imports/{id}/commit` (`SpreadsheetImport::createLead()`, `367–387`) and compare against `CrmController.php` (`127–158`); no `tasks` row or round-robin owner is created.
- **Priority 10 (Branch/Team Delete 500s):** Create a `call_session`, `crm_import_batch`, or `task` in a branch, then `DELETE /api/v1/organization/branches/{id}`; `OrganizationController.php` (`133–142`) skips checking those FK tables and triggers an unhandled database FK exception instead of 409 `STRUCTURE_IN_USE`.
- **Priority 11–12 (Escalations & Retries):** Seed an overdue `tasks` row (`related_type = 'lead_follow_up'`) and run `workforce:process-escalations` (`EscalationEngine.php` `60–75`), or simulate an FCM failure (`delivery_logs.status = 'failed'`) and run `ProcessNotificationRetries.php` (`24–30`); neither triggers escalation or retry.
- **Priority 13–14 (Missing Lead Search, Exports, Availability, Routing Tables, Usage):** Inspect `api/routes/api.php` and `2026_01_11_000000_create_telephony_core.php` (`188, 212, 227, 241, 258`); five telephony schema tables have no endpoints or UI, and no general CRM export/lead filter routes exist.
- **Priority 15–17 (Tests, Schedules & Notification UX):** Inspect `web/e2e/calling-ui.spec.ts` (`30, 33, 36`) vs `web/src/components/telephony.tsx` (`450–465, 530`), `NotificationService.php` (`364, 368, 380`), `ScheduleController.php` (`54`), and `web/src/components/schedules.tsx` (`127`). Full automated verification requires running `composer install`, `pnpm install`, Docker Compose (`api`, `mysql`, `redis`, `worker`, `scheduler`, `realtime`, `web`, `gateway`), `php artisan test`, `composer run lint`, `pnpm --dir web lint`, `pnpm --dir web typecheck`, `pnpm --dir web build`, and `pnpm --dir web test:e2e`.
- **Priority 18–21 (Manual Dial, Docs Drift, Assignment Replay & UX):** Inspect `WorkforceAccess.php` (`68, 80`), `contracts/openapi.yaml`, `web/src/lib/pages-preview.ts` (`27–32`), and `AssignmentEngine.php` (`65–69, 96–100, 175`).
