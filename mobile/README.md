# MY CONNECT Mobile

Flutter Android mobile client (`com.myconnect.myconnect`, version `1.0.0+2`) for the **MY CONNECT** telecaller workspace, designed to work alongside the Laravel API (`../api`) and Next.js Web workspace (`../web`).

## Key Capabilities

- **Authentication & Session Lifecycle:** Employee activation (`POST /api/v1/auth/activate`), password sign-in (`POST /api/v1/auth/login`), `/me` startup restore, `401` expiry cleanup, and `flutter_secure_storage` bearer token persistence.
- **Telecaller Workspace:** 4-tab shell (**Today**, **My Leads**, **Follow-ups**, **Activity**) with cursor pagination, debounced lead search, status filters, customer timelines, and IST-aware overdue/due-today/upcoming follow-ups.
- **Governed Telephony Integration:** All calling routes strictly through the Laravel backend (`POST /api/v1/calls` with idempotent UUID `client_request_id`, `2s` polling on `GET /api/v1/calls/{id}` while non-terminal, `409 DISPOSITION_REQUIRED` & `409 EMPLOYEE_BUSY` enforcement, mandatory outcome form `PUT /api/v1/calls/{id}/disposition`, local draft persistence, and inbound alert recovery). Zero telephony provider secrets or recording playback URLs exist in the mobile app.
- **Realtime Updates (Laravel Reverb):** Authenticates `private-employee.{userId}` via `POST /broadcasting/auth`, invalidates and re-fetches matching REST providers on `call.updated`, `call.disposition_required`, `follow_up.changed`, `lead.assigned`, and `inbound.alert`, reconnects with exponential backoff + jitter, and pauses socket connections when backgrounded >30s.
- **Push Notifications (FCM):** Registers tokens on `POST /api/v1/me/devices`, removes tokens on `DELETE /api/v1/me/devices` prior to clearing session, handles foreground/background/terminated data-only `{ "type", "id" }` payloads on high-importance channel `myconnect_calls`, and includes Android notification settings & Vivo/Oppo/Xiaomi troubleshooting guidance.
- **Feature-Flagged Private Documents:** Enabled in `API_MODE=mock` and gated behind `ENABLE_DOCUMENTS` (`false` by default in `API_MODE=live`) because document endpoints are not currently active on the backend.

## Folder Structure

```text
mobile/
├── android/                  # Android Gradle build, R8/ProGuard rules, MainActivity settings channel
├── docs/                     # Integration audit, contract diffs, backend requests, acceptance matrix
├── env/                      # Compile-time templates (dev.example.json, prod.example.json)
├── lib/
│   ├── app/                  # Router guards, AppShell, fail-fast live config gate
│   ├── core/                 # AppConfig, ApiEndpoints, Dio error mapping, Reverb & FCM services
│   ├── data/                 # OpenAPI generated client & mock/live repository implementations
│   └── features/             # Auth, Today, Leads, Customer, Follow-ups, Calls, Inbound, Activity, Profile
├── test/                     # 93 automated unit & widget tests across auth, telephony, Reverb, FCM, docs
├── INSTALL.md                # Android tester installation, permissions & OEM battery guide
└── pubspec.yaml
```

## Setup & Prerequisites

1. **Flutter SDK** (`>= 3.x`, Dart SDK `^3.14.2`) and Android SDK / `apksigner`.
2. **Firebase config (for live FCM builds):** Place your Android app's `google-services.json` at `mobile/android/app/google-services.json` (gitignored).
3. **Release signing (for release APKs):** Copy `android/key.properties.example` to `android/key.properties` (gitignored) and point to your release keystore.
4. **Compile-time environment file:** Copy `env/dev.example.json` to `env/dev.json` (or `env/prod.example.json` to `env/prod.json`, both gitignored).

### Environment Keys (`AppConfig`)

All configuration comes from compile-time `--dart-define` / `--dart-define-from-file` keys in [`lib/core/config/app_config.dart`](lib/core/config/app_config.dart):

- `API_MODE` (`mock` or `live`)
- `API_BASE` (required in `live` mode; **must end with `/api/v1`**, e.g. `http://10.0.2.2:8088/api/v1` on emulator, `http://127.0.0.1:8088/api/v1` via `adb reverse` on USB phone, or `https://<host>/api/v1` in production)
- `REVERB_HOST`, `REVERB_PORT`, `REVERB_APP_KEY`, `REVERB_TLS` (`true` or `false`)
- `ENABLE_DOCUMENTS` (`false` default in `live` mode; always enabled in `mock` mode)

In `API_MODE=live`, an empty, placeholder, or non-`/api/v1` `API_BASE` halts at startup with an explicit configuration error screen rather than falling back to mock data.

## Run, Test & Build

Run these commands from `mobile/`:

```bash
# Install dependencies
flutter pub get

# Static analysis and full automated test suite (93 tests)
flutter analyze
flutter test

# Run in offline synthetic mock mode
flutter run --dart-define=API_MODE=mock

# Run against live backend (dev/local)
flutter run -d <device-id> --dart-define-from-file=env/dev.json

# Build signed release APK for production/staging
flutter build apk --release --dart-define-from-file=env/prod.json

# Verify APK signature and size
apksigner verify --print-certs build/app/outputs/flutter-apk/app-release.apk
```

## FCM Payload Contract

- **Android Channel:** `myconnect_calls` (`Calls & Follow-ups`, `Importance.max`)
- **Payload (`data` block, high priority):**
  ```json
  {
    "type": "lead_assigned | follow_up_due | missed_call | pending_outcome | inbound_call",
    "id": "<string record id>"
  }
  ```
- **Tap Deep-Links:**
  - `lead_assigned` -> `/leads/{id}`
  - `follow_up_due` / `missed_call` -> `/follow-ups/{id}`
  - `pending_outcome` -> `/calls/{id}/outcome`
  - `inbound_call` -> `/inbound/{id}`

## Documentation

- [INSTALL.md](INSTALL.md) — Tester install steps, notification setup, and Vivo/Oppo/Xiaomi/Samsung autostart & battery guide
- [docs/ACCEPTANCE_RESULTS.md](docs/ACCEPTANCE_RESULTS.md) — Automated verification evidence and live device E2E matrix
- [docs/INTEGRATION_AUDIT.md](docs/INTEGRATION_AUDIT.md) — Route-by-route mobile ↔ Laravel audit
- [docs/BACKEND_REQUESTS.md](docs/BACKEND_REQUESTS.md) — Pending backend items (Exotel inbound/leg distinction, optional S3 documents)
