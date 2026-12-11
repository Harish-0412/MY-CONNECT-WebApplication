# Tier 5–7 remaining blockers

| Issue | Root cause / missing dependency | Risk | Required action | Owner |
| --- | --- | --- | --- | --- |
| Full backend/frontend test execution | No PHP/Composer/vendor; pnpm sandbox cannot initialize and web dependencies are absent | High | Run CI or trusted development environment with Docker, PHP 8.4, Composer and pnpm dependencies | Engineering/CI |
| Firebase runtime proof | Deployed project/API-key configuration and server-side lookup response unavailable | High | Configure matching secret-store values; run non-production login verification | Platform + Firebase admin |
| Reporting migration/runtime proof | Tier 5 files are uncommitted and have not run against MySQL in this environment | High | Review migrations; run feature tests and isolated migration/rollback rehearsal | Engineering/DBA |
| Provider/recording proof | No provider sandbox credentials or approved recording policy | High | Configure sandbox, verify webhook/recording lifecycle/access audit without real customer data | Telephony + privacy owner |
| Four-role pilot UAT/accessibility | No staging URL, pilot users or browser execution | High | Run checklist with synthetic data and retain redacted evidence | Product + QA |
| Backup/restore, alerts and capacity | No isolated infrastructure/monitoring access | High | Perform recovery, alert and load exercises per Tier 6 runbook | SRE |
| Pilot feedback | No participants have supplied feedback | Medium | Conduct pilot and enter real feedback only | Product owner |
