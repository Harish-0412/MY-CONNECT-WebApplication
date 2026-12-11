# Tier 6 operations runbook

All procedures apply to the approved production or isolated staging environment only. Do not run destructive commands, alter provider configuration, or access recordings without the listed authority and a change/incident record. Logs, tickets, and screenshots must omit customer data, credentials, tokens, and recording URLs.

## 1. Support procedure

**Use:** user cannot access a permitted screen or complete a workflow. **Authorized:** support agent; branch-scoped issues escalate to Branch Admin, access issues to Super Admin. **Preconditions:** ticket ID, user/role, timestamp, non-sensitive reproduction.

1. Confirm service health and the user's organization, branch/team scope, account status, and session version.
2. Reproduce with a synthetic or support account; never ask for a password or token.
3. Check the scoped audit trail and request ID. Escalate suspected authorization, privacy, or data exposure immediately.
4. Verify recovery with the reporter and attach redacted evidence. If unresolved, assign engineering owner and incident severity.

## 2. Outage routing and 3. incident response

**Use:** API, web, database, Redis, worker, storage, or telephony health fails. **Authorized:** on-call SRE; incident commander for severity High/Critical. **Preconditions:** incident ID, current deployment version, access to monitoring.

1. Declare severity, page the service owner, and record impact/start time.
2. Check `/up`, gateway, database connectivity, Redis, worker/scheduler heartbeats, queue delay, provider status, and error-rate dashboards.
3. Preserve logs and request/correlation IDs; do not include payloads or secrets.
4. For telephony degradation, route via the approved provider-side fallback/voicemail configuration and pause unsafe retries. For data/security events, stop affected privileged operations and follow the security incident process.
5. Recover only through the applicable runbook below. Confirm health checks, queue delay, duplicate-call protection, and reconciliation before closing; publish a redacted incident timeline and follow-up actions.

## 4. Data erasure

**Use:** an approved privacy erasure request. **Authorized:** designated privacy officer plus Super Admin; storage/provider deletion requires dual approval. **Preconditions:** verified request, approved policy basis, no lawful hold, isolated restore plan.

1. Confirm request ID, identity verification, approval, scope, and absence of retention hold.
2. Fulfil through the privacy workflow; capture its audit event and backend result. Do not announce success until processing has confirmed it.
3. Use the approved storage/provider procedure to delete eligible recording/provider copies, temporary exports and caches. Retain only minimal approved audit evidence.
4. Verify contact suppression, erased UI state, unavailable objects/exports, and provider result. Record each system's result.
5. Register the deletion with backup/restore controls so outstanding erasures are reapplied before any restored data becomes user-accessible. Escalate partial failures as privacy incidents.

## 5. Backup restoration

**Use:** scheduled recovery rehearsal or approved restoration. **Authorized:** SRE/database administrator; privacy officer observes if personal data is involved. **Preconditions:** encrypted backup ID/checksum, isolated network/account, change record, approved RPO/RTO target.

1. Verify backup encryption, retention, checksum/integrity, and access controls.
2. Restore database and required private objects into a new isolated environment; never overwrite production for a rehearsal.
3. Apply migrations compatible with the target release, configure non-production secrets, and prevent outbound email/calls/webhooks.
4. Reapply outstanding erasures/holds before granting user access.
5. Verify a synthetic account, scoped queries, a report total, queue startup, and object privacy. Record start/end time, restore point, RPO, RTO, checksum, and result. Destroy the isolated restore only under the approved retention procedure.

## 6. Deployment rollback

**Use:** a verified regression after deployment. **Authorized:** release manager and on-call SRE. **Preconditions:** incident/change ID, current/previous image tag, migration compatibility review, backup confirmation.

1. Pause rollout and record active version, configuration revision, migration list, and queue depth.
2. Verify the previous image is available and its migrations are forward-compatible. Do not blindly reverse database migrations.
3. Route traffic to the prior image, restore approved configuration, then restart API, workers, scheduler, and realtime services in the deployment playbook's order.
4. Verify `/up`, authenticated synthetic read, queue recovery, provider webhook authentication, and no duplicate jobs/calls. Reconcile stale calls after recovery.
5. Record the version, timestamps, evidence, and follow-up; escalate if database compatibility prevents rollback.

## 7. Provider outage handling

**Use:** call initiation failures, callback delay, or provider outage. **Authorized:** telephony owner/on-call SRE. **Preconditions:** provider status evidence and approved fallback routing.

1. Confirm failures with synthetic/provider status evidence; do not retry uncertain calls that may reach customers.
2. Enable only the pre-approved provider-side fallback/voicemail route. Notify branch operations using approved channels.
3. Monitor missed-call intake and quarantined/delayed webhooks. When provider recovers, reconcile stale calls and deduplicate events before scheduling callbacks.
4. Verify with one approved synthetic call, then document impact and provider case reference.

## 8. Queue recovery

**Use:** queue delay, failed job, or worker crash. **Authorized:** on-call SRE. **Preconditions:** queue metric, failed-job ID, current worker version.

1. Check Redis/database availability, worker process health, queue depth/age, and failed jobs.
2. Correct the underlying dependency; do not bulk-retry unknown jobs.
3. Restart the affected worker through the platform deployment control, then retry a single identified idempotent job where authorized.
4. Verify queue age falls, jobs complete once, and notification/call/import/report totals reconcile. Escalate poison messages or duplicate effects.

## 9. Recording lifecycle failure

**Use:** recording remains pending, inaccessible, incorrectly exposed, or deletion fails. **Authorized:** privacy officer and telephony owner; playback requires existing recording access authority. **Preconditions:** recording ID, authorized case, no raw URL in ticket.

1. Confirm eligibility/notice state, call ownership, storage privacy, and provider event processing without opening the object unnecessarily.
2. Retry only the approved idempotent retrieval/deletion job; never copy recordings into tickets or public storage.
3. Verify status, encryption/private access, expiration, audit trail, and provider-copy result. For exposure or failed erasure, invoke incident response.

## 10. Staged branch expansion

**Use:** after representative branch pilot acceptance. **Authorized:** product owner, privacy/security owner, release manager, and affected Branch Admin. **Preconditions:** signed pilot acceptance, capacity/budget evidence, provider capacity approval, open-risk register.

1. Expand one branch/team cohort at a time using approved configuration and synthetic smoke tests.
2. Monitor call failures, queue delay, import errors, missed-call rate, storage, error rate, and privacy/security alerts for the agreed observation window.
3. Stop expansion and roll back routing/configuration on any threshold breach, authorization issue, or privacy incident.
4. Record cohort, versions, configuration revision, metrics, defects, approvals, and final go/no-go decision.
