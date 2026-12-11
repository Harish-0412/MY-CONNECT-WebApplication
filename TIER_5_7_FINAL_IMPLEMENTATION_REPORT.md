# Tier 5–7 final implementation report

Date: 2026-12-11  
Status: **conditional; not production-complete**.

## Implemented in this pass

- Fixed Firebase deployment configuration propagation. `FIREBASE_PROJECT_ID` and `FIREBASE_WEB_API_KEY` are now documented as required environment-variable names and passed to the existing shared Laravel Compose environment. This preserves the existing Firebase/browser-session architecture.
- Preserved and reviewed the existing uncommitted Tier 5 reporting implementation: reporting controller/services/jobs, reporting migrations, role-scope tests, metric tests, reconciliation/billing, queued private exports, and report UI.
- Preserved Tier 6 hardening already in the worktree: webhook authentication enforcement, local/testing-only fake simulation, tenant-filtered provider-event inbox, formula-prefix import rejection, and Tier 6 runbooks/UAT artifacts.
- Added [FIREBASE_401_DIAGNOSTIC_REPORT.md](FIREBASE_401_DIAGNOSTIC_REPORT.md), which traces the Firebase 401 and its configuration root cause.

## Root causes addressed

| Issue | Root cause | Correction | Verification |
| --- | --- | --- | --- |
| Firebase session 401 when runtime configuration differs | Browser Firebase project is fixed in the client; Laravel validates `iss`/`aud` using runtime configuration, but Compose omitted `FIREBASE_PROJECT_ID` and `FIREBASE_WEB_API_KEY` | Added blank documented environment names and forwarded both through `compose.yaml` and `compose.staging.yaml` | `docker compose ... config --quiet` passed with synthetic values |
| Staging webhook bypass | Staging had no mandatory verifiable webhook identity | Existing Tier 6 change requires a token or IP allow-list in every environment | Static review; integration test blocked |
| Tenant provider-event visibility | Inbox rows were previously unscoped | Existing Tier 6 migration/ingest association and actor organization filter | Regression test added; execution blocked |

## Files changed in this pass

- `.env.example`
- `.env.staging.example`
- `compose.yaml`
- `compose.staging.yaml`
- `FIREBASE_401_DIAGNOSTIC_REPORT.md`
- This report and the associated final UAT/deployment/blocker reports.

No database migration was added or changed in this pass. The worktree includes uncommitted Tier 5 migrations (`2026_12_11_000000` through `000002`) and the Tier 6 provider-inbox migration (`000003`); they must be reviewed and tested together before deployment.

## Tests actually executed

| Check | Result |
| --- | --- |
| `git diff --check` | PASS |
| `docker compose -f compose.yaml -f compose.staging.yaml config --quiet` with synthetic required values | PASS |
| `pnpm --dir web lint` | BLOCKED: sandbox denied pnpm workspace symlink creation before lint ran |
| Laravel feature tests / Composer lint | BLOCKED: PHP, Composer, and `api/vendor` are unavailable |
| Frontend typecheck/build/Playwright | BLOCKED: `web/node_modules` is absent and pnpm cannot initialize in this sandbox |

## APIs and security scope

- Firebase session endpoint remains `POST /api/v1/identity/firebase/session` with body field `id_token`; no authentication check was disabled and no header contract was changed.
- Report APIs remain under Sanctum plus `RequireIdentitySession`; Tier 5 tests cover out-of-scope filter denials and export scope.
- No external provider, notification, production data, deployment, or Git push was used.

## Remaining work

See `TIER_5_7_REMAINING_BLOCKERS.md`. Tier 7 pilot feedback remains awaiting actual users; no feedback has been fabricated.
