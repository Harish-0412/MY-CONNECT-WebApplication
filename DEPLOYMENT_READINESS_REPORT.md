# Deployment readiness report

Date: 2026-12-11  
Branch: `main`  
Verdict: **NOT SAFE to treat as deployment-ready; GitHub push is CONDITIONALLY safe only for CI review, not for production rollout.**

## Push behavior

`.github/workflows/phase0.yml` runs on every push and pull request. It installs web dependencies, validates generated contract/types, lints/typechecks the web app, builds/tests the API in Docker, starts a disposable Compose stack, runs selected Playwright checks, and uploads an image archive. It does **not** contain a production deployment, remote migration, or push-to-host step.

## Current worktree

The worktree is dirty and includes substantial uncommitted Tier 5 reporting implementation plus Tier 6 changes and documentation. Review and commit only intended files; do not assume all untracked files are newly created in this pass.

## Validation

| Requirement | Status | Evidence |
| --- | --- | --- |
| Diff whitespace | PASS | `git diff --check` passed |
| Compose syntax/configuration | PASS | Combined Compose config passed with synthetic required values |
| Frontend production build | BLOCKED | `web/node_modules` absent; pnpm cannot create required sandbox symlink |
| Backend lint/tests | BLOCKED | PHP/Composer and `api/vendor` absent |
| CI workflow inspection | PASS | CI is build/test/package only; no deployment action observed |
| Migration safety | CONDITIONAL | New Tier 5/6 migrations require execution against an isolated MySQL backup/restore rehearsal |
| Firebase configuration | CONDITIONAL | Set matching `FIREBASE_PROJECT_ID` and `FIREBASE_WEB_API_KEY` in secret storage before deployment; never commit values |

## Required environment configuration

Existing required database, Redis, storage, mail, app-key, telephony and Firebase/FCM variables remain required. The newly documented Firebase variables are `FIREBASE_PROJECT_ID` and `FIREBASE_WEB_API_KEY`. Populate them only through the approved secret store and verify they match the browser Firebase project.

## Gate before a deployment push

1. Run CI or a local equivalent with dependency installation and Docker available.
2. Execute all reporting, Firebase, telephony, privacy and authorization feature tests.
3. Review every uncommitted Tier 5/6 migration and run it against an isolated database restore.
4. Verify Firebase session login with a non-production account and matching backend configuration.
5. Obtain staging evidence for provider, backups/restore, alerts, privacy lifecycle and role UAT.
