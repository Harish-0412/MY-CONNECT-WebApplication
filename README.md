<div align="center">

# MY CONNECT

**Enterprise Multi-Branch Workforce, Branch-Isolated CRM, Cloud Telephony & Workflow Automation Platform**

[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](api/composer.json)
[![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4?style=for-the-badge&logo=php&logoColor=white)](api/composer.json)
[![Next.js 16](https://img.shields.io/badge/Next.js-16.5-000000?style=for-the-badge&logo=nextdotjs&logoColor=white)](web/package.json)
[![React 19](https://img.shields.io/badge/React-19.3-61DAFB?style=for-the-badge&logo=react&logoColor=black)](web/package.json)
[![MySQL 8.4](https://img.shields.io/badge/MySQL-8.4-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](compose.yaml)
[![Redis 8.6](https://img.shields.io/badge/Redis-8.6-DC382D?style=for-the-badge&logo=redis&logoColor=white)](compose.yaml)
[![Firebase FCM](https://img.shields.io/badge/Firebase-Auth%20%26%20FCM-FFCA28?style=for-the-badge&logo=firebase&logoColor=black)](api/config/firebase.php)
[![Docker Compose](https://img.shields.io/badge/Docker-Compose-2496ED?style=for-the-badge&logo=docker&logoColor=white)](compose.yaml)

[Demo Walkthrough](#-demo-walkthrough) • [Why MY CONNECT](#-what-makes-my-connect-unique) • [Capabilities](#-core-capabilities) • [Architecture](#-system-architecture) • [Quick Start](#-getting-started) • [Verification](#-verification--ci) • [Roadmap](#-roadmap--planned-integrations)

</div>

---

**MY CONNECT** unifies multi-branch organizational governance, privacy-hardened lead management, governed cloud telephony, and time-zone-safe workflow automation inside a single role-scoped web application. Built with a **Laravel 13** API backend, a **Next.js 16 / React 19** frontend, **MySQL 8.4**, **Redis 8.6**, **Firebase Auth & FCM**, **S3-compatible object storage**, and an **Exotel / simulated telephony engine**, the platform enforces strict branch data isolation while giving Super Admins, Branch Admins, Team Leaders, and Employees tailored operational command centers.

---

## 🎬 Demo Walkthrough

> [!NOTE]
> **Video Embed Ready:** Upload your compressed demo clip (`< 10 MB`) to a GitHub issue or paste your hosted video / release asset link on the line below to render an interactive player directly in this README.

<!-- Replace the placeholder line below with your GitHub user-attachments video URL (e.g. https://github.com/user-attachments/assets/<id>) or hosted demo link -->
📹 **Application Demo Video:** *Pending upload — attach a compressed clip (`< 10 MB`) via GitHub Issues or link a hosted walkthrough URL here.*

You can also explore the application locally right away via:
- **`/welcome`** — Interactive product landing experience with scroll-linked feature showcase, role scope diagram, and guided preview tour ([landing-page.md](docs/landing-page.md)).
- **`/demo`** — Isolated Phase 0 interactive fixture workspace (when `PHASE0_DEMO_SESSIONS=true` or built with `NEXT_PUBLIC_PAGES_PREVIEW=true` for GitHub Pages).

---

## ✨ What Makes MY CONNECT Unique

| Differentiator | How It Works in MY CONNECT |
| :--- | :--- |
| **Zero-Leakage Branch Isolation + Blind Phone Lookup** | Customer phone numbers are encrypted at rest and indexed via an organization-scoped HMAC lookup (`crm_phone_index`), enabling duplicate & cross-branch conflict detection without exposing another branch's records. |
| **Central Dual-Number Telephony Governance** | A single Super Admin–managed telephony configuration enforces **centralized `incoming_number` & `outgoing_number`** identities with zero branch-level credential overrides, paired with an employee availability routing snapshot and multi-tier admission quotas. |
| **Mandatory Post-Call Disposition Blocking** | Moving a call to a `terminal` state automatically locks subsequent outbound dialing (`CallAdmissionPolicy`) until the agent logs an outcome, lead stage transition, and follow-up task—with audited supervisor correction support. |
| **Instant Live Access Revocation (SSE + Session Invalidation)** | Role changes, branch transfers, and employee offboarding immediately revoke active sessions and push real-time invalidation signals over Server-Sent Events (`/api/v1/workforce/events`). |
| **Globally Unique Retired-Never-Reused Extensions** | Staff extensions (`1000–999999`) are reserved in `extension_reservations` and permanently retired upon offboarding so historical call records and identities never collide. |
| **DST- & Month-End-Safe Automation + Tier 4 Release Proof** | Recurring schedules preserve original wall-clock intent across IANA time zones, DST gaps, and short months, while a staging-only **Tier 4 Proof** runner validates live workers, SLA reminders, and queue consistency before sign-off. |
| **Bulk Organization Spreadsheet Onboarding** | Super Admins can preview, validate, and atomically provision branches, departments, teams, leaders, workers, extensions, and call endpoints from a single CSV/XLSX template. |

---

## 🧩 Core Capabilities

### 1. Identity, Security & Privileged Governance
- **Cookie-Backed Sanctum SPA Sessions + TOTP MFA:** Same-origin session cookies (`HttpOnly`, `SameSite=Lax`, `Secure` on staging) paired with CSRF protection, rate-limited identity routes, `google2fa` + QR enrollment, password recovery, and invitation activation.
- **Firebase Identity Integration:** Supports Firebase session exchange and invitation acceptance alongside native workspace credentials.
- **Employee Lifecycle & Governance Audit:** Scoped onboarding/invitations, role & team transitions with optimistic locking, live deactivation, Super Admin last-active safeguards, and an immutable privileged audit log.

### 2. Multi-Branch Organization & Bulk Setup
- **Hierarchical Structure:** Manage **Organization → Branches → Departments → Teams** with capacity metadata, structure-in-use protection, and concurrent edit conflict detection (`409 Conflict`).
- **Bulk Spreadsheet Provisioning:** Downloadable template, row-level validation preview, and transactional commit for rapid multi-branch rollout (`OrganizationBulkSetupController`).

### 3. Branch-Isolated CRM, Imports & Privacy Compliance
- **Lead Intake & Customer Timelines:** Encrypted contact records, configurable lead sources/stages/outcomes (`CrmCatalogController`), timestamped interaction notes, and attribution tracking.
- **Hardened CSV / XLSX Lead Imports:** Multi-step preview & commit pipeline (`SpreadsheetImport`) with formula-injection neutralization, duplicate checks, and downloadable error CSV reports.
- **Manual, Bulk & Round-Robin Assignment:** Queue views, fair round-robin distribution (`AssignmentEngine`), reassignment safeguards, and immutable assignment history.
- **Privacy & Consent Controls:** Contact preference tracking and workflow-driven privacy request intake, transitions, and fulfilment (`PrivacyController`).

### 4. Governed Cloud Telephony & Work Queues
- **Exotel Click-to-Call + Fake Proof Provider:** Supports live Exotel `Calls/connect.json` bridging and `Calls/{Sid}.json` reconciliation as well as deterministic local simulation (`FakeTelephonyProvider`).
- **Call Admission Policy Guards:** Enforces DND/suppression checks, domestic allowlists & blocked prefixes, business contact windows, pending-disposition locks, and per-minute / daily / concurrent organization, branch, and employee caps.
- **Durable Webhook Inbox & Stale Call Reconciliation:** Idempotent `provider_event_inbox` ingestion, monotonic call states (`requested → ringing → connected → terminal`), and scheduled `ReconcileStaleCalls` recovery.
- **Employee Availability & Unified Follow-Up Tasks:** Live availability toggling/routing snapshots (`AvailabilityController`) and shared CRM + calling follow-up task queues with SLA deadlines.

### 5. Role-Scoped Command Centers & Operational Reporting
- **Tailored Workspace Dashboards:** Dedicated command centers (`RoleOperations`) and operational reports (`RoleReports`) for Super Admins, Branch Admins, Team Leaders, and Employees, plus an interactive guided tour (`DashboardTour`) and onboarding tracker.
- **14-Day Pipeline & Calling Health Metrics:** Real-time counts for leads in scope, unassigned queues, due/overdue callbacks, active calls, pending dispositions, branch/team/member breakdowns, and unread governance/inbox alerts.

### 6. Org-Wide Messaging, Schedules, FCM Push & Delivery Operations
- **Threaded Colleague Messaging & Inbox:** Cross-branch colleague discovery, threaded direct messages & replies, live SSE updates, unread counters, and read/acknowledge workflows (`NotificationController`).
- **Firebase Cloud Messaging (FCM):** HTTP v1 OAuth2 push notifications (`FcmService`) with device token registration and service worker background delivery (`firebase-messaging-sw.js`) wired into messaging, schedules, task reminders, escalations, and retries.
- **Bounded Calendar & SLA Escalation Engine:** 62-day / 500-event expanded schedule calendar, missed-acknowledgement escalation levels, delivery operations recovery UI, and automated worker heartbeats.

---

## 👥 Role-Based Access & Phase 0 Fixture

| Role | Scope | Key Responsibilities | Phase 0 Fixture Identity |
| :--- | :--- | :--- | :--- |
| **Super Admin** | Organization | Central dual-number telephony settings, org & bulk setup, admin governance, global CRM, readiness & Tier 4 proof | **Anika Rao** (`All 11 fixture identities`) |
| **Branch Admin** | Assigned Branch | Branch teams & staff lifecycle, CSV/XLSX lead imports, branch assignment queues, branch reporting & privacy | **Mira Iyer** (`Bengaluru — 5 identities`) |
| **Team Leader** | Assigned Team | Team directory, lead distribution, call monitoring, supervisor disposition correction, overdue SLA follow-ups | **Arjun Nair** (`Bengaluru Intake — 3 identities`) |
| **Employee** | Own Work | Calling endpoint & availability setup, assigned/manual outbound dialing, mandatory dispositions, callbacks & inbox | **Neha Menon** (`Active`) · **Tara Sen** (`Offboarded`) |

---

## 🏗 System Architecture

```mermaid
flowchart LR
    User["Browser Workspace (Next.js 16 / React 19)"] -->|"Same-Origin HTTPS + CSRF"| Gateway["Caddy 2.11 Reverse Proxy"]
    Gateway -->|"/api/v1 & /sanctum/*"| API["Laravel 13 API (PHP 8.4)"]
    Gateway -->|"/api/v1/workforce/events"| Realtime["SSE Realtime Service"]
    Gateway -->|"/*"| Web["Next.js App Server"]

    API --> MySQL["MySQL 8.4 (Primary Data)"]
    API --> Redis["Redis 8.6 (Sessions, Cache, Queues)"]
    Realtime --> Redis

    Redis --> Worker["Queue Worker (Webhooks, Imports, FCM, Retries)"]
    Scheduler["Laravel Scheduler"] --> Redis

    API --> S3["Private S3-Compatible Object Storage"]
    API --> Exotel["Exotel Cloud Telephony API"]
    Worker --> FCM["Firebase Cloud Messaging (HTTP v1)"]
    API --> SMTP["SMTP / Brevo Mailer"]
```

---

## 🛠 Tech Stack & Repository Structure

| Layer | Technologies |
| :--- | :--- |
| **Backend API** | PHP 8.4, Laravel 13, Laravel Sanctum 4, Predis, Google2FA, BaconQrCode, libphonenumber, Flysystem S3 |
| **Frontend Web** | Next.js 16.5 (App Router), React 19.3, TypeScript 5.9, CSS Modules, Lucide Icons, Motion, Firebase SDK 13, `openapi-typescript` |
| **Data & Infra** | MySQL 8.4 (plus Postgres staging/Render support in API Dockerfile), Redis 8.6, Caddy 2.11, Docker Compose |
| **Quality & CI** | PHPUnit 12, Laravel Pint, ESLint 9, TypeScript `tsc`, Playwright + Axe Accessibility (`@axe-core/playwright`), GitHub Actions |

```text
.
├── api/            # Laravel 13 API, domain services (Identity, Crm, Telephony, Workflow, Readiness), jobs & tests
├── web/            # Next.js 16 frontend, role-scoped dashboards, /welcome landing page & Playwright E2E suite
├── contracts/      # OpenAPI 3 specification (openapi.yaml) driving generated TypeScript client types
├── fixtures/       # Deterministic Phase 0 synthetic organizations, users & telephony events
├── infra/          # Caddy gateway config and environment infrastructure definitions
├── scripts/        # Local environment bootstrapper (init-local.mjs)
├── docs/           # Architecture, CRM, identity, telephony proof, staging & Tier 4 operational runbooks
├── compose.yaml    # Multi-service local stack (mysql, redis, migrate, api, worker, realtime, scheduler, web, gateway)
└── compose.staging.yaml
```

---

## 🚀 Getting Started

### Prerequisites
- **Node.js 24** & **pnpm 11.25.0**
- **Docker** with the **Compose** plugin

### 1. Start the Full Local Stack
Run from the repository root:

```sh
node scripts/init-local.mjs
docker compose build api web
docker compose up -d --no-build
```

Once running:
- **Application Gateway:** [http://localhost:8080](http://localhost:8080) (`/api/v1`, `/sanctum/csrf-cookie`, and `/up` route to Laravel; all UI routes serve from Next.js).
- **Local SMTP Inbox (Mailpit):** [http://localhost:8025](http://localhost:8025) for inspecting invitation, MFA, and password-reset emails.
- **Standalone Frontend Dev Server (Optional):** Run `pnpm --dir web dev` on port `3000` (proxies API/CSRF calls to `http://127.0.0.1:8080` by default; override with `MY_CONNECT_API_PROXY`).

### 2. Enable Isolated Phase 0 Demo & Proof
The database starts clean with an empty workforce. To seed the synthetic 2-branch fixture and run the isolated telephony proof:

1. Set `PHASE0_DEMO_SESSIONS=true` in `.env` and recreate `api` and `web`.
2. Run the seed, fake telephony proof, and infrastructure health check:

```sh
docker compose exec --user www-data api php artisan db:seed
docker compose exec --user www-data api php artisan phase0:fake-proof
docker compose exec --user www-data api php artisan phase0:check
```

3. Open **`http://localhost:8080/demo`** to switch between `Anika Rao`, `Mira Iyer`, `Arjun Nair`, and `Neha Menon`.

*(Allow up to 60 seconds after startup for the scheduler heartbeat check in `phase0:check`.)*

### 3. Static GitHub Pages Preview
Build a client-side synthetic demo bundle (resets on reload; connected workflows require the Laravel stack):

```sh
NEXT_PUBLIC_PAGES_PREVIEW=true pnpm --dir web build
```

The static export outputs to `web/out` using base path `/MY-CONNECT-WebApplication` (override via `PAGES_BASE_PATH`). Publish `web/out` with a `.nojekyll` file to `gh-pages`.

---

## 🧪 Verification & CI

The [GitHub Actions workflow](.github/workflows/phase0.yml) enforces contract parity, static analysis, backend unit/feature tests, infrastructure readiness, and end-to-end Playwright journeys across the HTTPS staging gateway:

```sh
# Frontend dependencies, OpenAPI contract parity, lint & typecheck
npm install --global pnpm@11.25.0
pnpm --dir web install --frozen-lockfile
pnpm --dir web contract
pnpm --dir web lint
pnpm --dir web typecheck

# Backend lint & PHPUnit suite inside CI container
docker build --target ci -f api/Dockerfile -t my-connect-api-ci .
docker run --rm my-connect-api-ci composer lint
docker run --rm my-connect-api-ci composer test

# Playwright E2E tests against the running stack
pnpm --dir web exec playwright install chromium
pnpm --dir web test:e2e tier1.spec.ts
pnpm --dir web test:e2e workspace.spec.ts   # Requires PHASE0_DEMO_SESSIONS=true & seeded DB
```

### Staging Deployment
Use `compose.staging.yaml` with a verified CI image archive (`staging-images.tar.gz`), dedicated MySQL/Redis, external private S3 storage (`Block Public Access` enabled), and ports `80/443` for Caddy TLS:

```sh
docker load -i staging-images.tar.gz
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml config --quiet
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml up -d --no-build
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml exec --user www-data api php artisan phase0:check
```

---

## 📚 Documentation & Runbooks

| Document | Scope |
| :--- | :--- |
| [MY-CONNECT-IMPLEMENTATION-PLAN.md](MY-CONNECT-IMPLEMENTATION-PLAN.md) | End-to-end architecture & tiered implementation blueprint |
| [HACKATHON-ALIGNMENT-ANALYSIS.md](HACKATHON-ALIGNMENT-ANALYSIS.md) | Problem-statement alignment & gap analysis baseline |
| [docs/identity-workforce.md](docs/identity-workforce.md) | Provisioning, MFA, employee lifecycle & revocation runbook |
| [docs/branch-crm.md](docs/branch-crm.md) | Customer search, lead intake, timelines & phone-key rotation |
| [docs/tier2-operations.md](docs/tier2-operations.md) | Spreadsheet imports, assignment queues & privacy workflows |
| [docs/tier4-workflow-plan.md](docs/tier4-workflow-plan.md) | Schedules, SLA policies, delivery operations & release proof |
| [docs/provider-proof.md](docs/provider-proof.md) | Exotel / Plivo telephony verification checklist & fallback proof |
| [docs/staging-readiness.md](docs/staging-readiness.md) | Staging secrets, live infrastructure checks & Super Admin sign-offs |

---

## 🗺 Roadmap & Planned Integrations

The following capabilities are planned for upcoming releases and are **not yet implemented** in the current codebase:

- [ ] **Flutter Mobile Apps (Android & iOS) + Bearer Token Auth:** Add Sanctum `HasApiTokens` support on `User` and mobile token endpoints alongside native Android/iOS employee apps for dialing, FCM incoming call alerts, and post-call dispositions.
- [ ] **Automatic Call Recording & Admin Playback:** Enable `recording_eligible` under org policy, add a queued Exotel-to-private-S3 recording ingestion job, and expose a Super/Branch Admin signed playback player logged to `recording_access_logs`.
- [ ] **Live Inbound Call Routing & Transfers:** Add a live Exotel Passthru/IVR webhook endpoint backed by `ContactPhones::lookup()` to route real inbound calls to assigned agents/branch queues and execute live `call_legs` transfers.
- [ ] **Exportable Analytics (XLSX, CSV & PDF):** Expand the current in-app operational reports with downloadable branch/employee call volume, duration, conversion, and productivity reports in Excel, CSV, and PDF formats.
- [ ] **Laravel Reverb WebSockets:** Upgrade calling workspace status updates from 3-second polling to full-duplex WebSocket events alongside the existing SSE workforce stream and FCM push channels.
