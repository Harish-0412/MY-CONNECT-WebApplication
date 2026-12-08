# Workforce revocation and privileged governance

## T1-05 · Revocation and history

The browser uses a same-origin server-sent event stream at GET /api/v1/workforce/events. The stream uses the existing Sanctum session and loads fresh scope before sending protected data. Offboarding, a role or membership move, and password reset invalidate the old access version. Logout closes the signed-out browser session. A revoked stream emits an access-revoked event and closes. Serve the route through the dedicated realtime Compose service to keep long-lived connections separate from ordinary API requests.

Workforce changes write an event to the workforce_events table in the same transaction as the change. An offboarding event includes a unique event_key, the employee and organization IDs, previous scope, timestamp, access version, and inactive state. This durable journal remains available across worker and server restarts. Later CRM and telephony consumers can checkpoint the sequence per organization and use event_key to deduplicate processing. The browser receives only the event type, scoped employee identifier, and time. Reconnects resume from an opaque cursor tied to the same employee and access version.

An administrator supplies a reason when deactivating staff or changing their access scope or call endpoint. The API records dated membership changes and retires extensions, and the privileged audit retains the reason and the relevant scope. WORKFORCE_STREAM_SECONDS and WORKFORCE_STREAM_POLL_MS configure the connection window and revocation check interval. Check buffering through the deployed gateway before accepting the stream on staging.

## T1-06 · Privileged controls

1. Provision the first Super Admin with the existing workforce:bootstrap command. After activation, enroll an authenticator and save the one-use recovery codes securely.
2. From an authenticated Super Admin session, POST /api/v1/governance/administrators with the second person’s name, email, and reason. The invitation belongs to the authenticated administrator’s organization. Have the second person activate it and enroll MFA. GET /api/v1/governance/administrators shows ready once both steps are complete.
3. Confirm the second administrator can sign in independently. Verify a recovery code can satisfy the MFA challenge once. Keep both administrators ready before pilot.
4. To deactivate an administrator, send their current revision and a reason to POST /api/v1/governance/administrators/{employee}/deactivate. The organization lock serializes changes, and the service checks the actor again after acquiring the lock. The API returns LAST_ACTIVE_SUPER_ADMIN if the change would leave the organization without an active administrator with confirmed MFA. Pending invitations and pending enrollment do not count.

GET /api/v1/governance/audit returns paginated records for the signed-in Super Admin’s organization. Each entry carries the actor, action, target, scope snapshot, event time, and reason. It can be filtered by target_employee_id. Credentials, recovery codes, and call endpoint values stay out of the audit response. The audit and administrator management screens can use these typed API contracts when Developer A merges the workspace UI. Provider credential changes and bulk-export approval rules remain product decisions for their dependent work.

## Verification

Run the identity and workforce suite against a fresh deployment with the real gateway, database, queue worker, and SMTP service.

~~~sh
pnpm --dir web test:e2e tier1.spec.ts
~~~

The T1-05/T1-06 browser journey opens real streams in separate browser contexts, changes and removes scope, verifies that authorized delivery continues, and races two administrator deactivations. The PHP suite covers event durability and rollback, scoped audit reads, and attempts to deactivate the last ready administrator. Browser runs use newly provisioned records with the Phase 0 demo disabled.
