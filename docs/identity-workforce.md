# Identity and employee lifecycle

## Firebase onboarding

New workspace owners start at `/register`. Firebase Authentication sends the mailbox-verification link and handles password reset and authenticator enrollment. The API exchanges a verified Firebase ID token for a same-origin workspace session. Super Admin and Branch Admin sessions require proof of a completed TOTP challenge. Each new workspace starts with the branch and business time zone chosen during onboarding.

Configure project `my-connect-63690` before accepting registrations.

1. Enable Email/Password authentication and configure the Firebase password policy and email templates. Add the deployment hostname to Firebase Authentication’s authorized domains. [Firebase email authentication](https://firebase.google.com/docs/auth/web/password-auth) · [Authorized email action domains](https://firebase.google.com/docs/auth/web/passing-state-in-email-actions)
2. Enable Identity Platform and TOTP for the project using authorized project credentials. If an administrator loses their authenticator, an authorized Firebase operator verifies their identity and resets the factor so they can enroll again. [TOTP setup](https://firebase.google.com/docs/auth/web/totp-mfa)
3. Provision the default Cloud Firestore database and deploy the `workspaceOnboarding` rules. For a database with existing rules, merge that collection’s rules into the deployed ruleset before publishing. The collection stores owner-only onboarding details and dashboard preferences. The Laravel database provides branch, workforce, CRM and audit records. [Onboarding rules](../firestore.rules)
4. Run the Laravel migrations. Use a controlled mailbox to verify signup, email delivery, authenticator enrollment, sign-in, password reset, and a saved dashboard preference after reload. Time the flow from registration to the dashboard on a phone, including the email and authenticator steps.

Invited staff open the workspace invitation delivered by the Laravel mail queue. They sign up or sign in with the invited email and verify it with Firebase. The API checks both proofs before attaching the invited role and scope. Previously activated Laravel accounts can sign in at `/?auth=legacy` and request recovery at `/forgot-password?auth=legacy`.

## Start an organization

Start the stack as described in the [project setup](../README.md). Run these commands with your organization, time zone, administrator name, and controlled mailbox. The bootstrap command prints the new organization ID and queues its first administrator invitation. Use that ID to add any number of branches and teams. These operator commands cover initial setup ahead of the organization-management screens.

~~~sh
docker compose exec --user www-data api php artisan workforce:bootstrap "Your organization" "Asia/Kolkata" "Administrator name" "admin@your-domain.example"
docker compose exec --user www-data api php artisan workforce:add-team "organization-id-from-bootstrap" "Branch name" "Team name"
~~~

Open the invitation from the SMTP inbox and create a Firebase account with the invited email. Verify the address, return to the invitation, and enroll an authenticator for administrator access. After sign-in, open **Organization structure** and choose **Employee management** to invite staff, change team or role, configure a callable endpoint, inspect dated memberships, or deactivate a member. The server supplies the permitted roles, branches, and teams for the current administrator.

If a pending invitation expires, use **Resend invitation** or the operator command for an initial administrator. A replacement link invalidates the prior one.

~~~sh
docker compose exec --user www-data api php artisan workforce:resend "admin@your-domain.example"
~~~

## Configuration and data integrity

| Concern | Configuration or invariant |
| --- | --- |
| Mail delivery | Configure MAIL_HOST, MAIL_PORT, MAIL_SCHEME, MAIL_USERNAME, MAIL_PASSWORD, and MAIL_FROM_ADDRESS for the approved relay. The queue worker delivers workforce invitations and legacy recovery links. Firebase delivers verification and recovery links for Firebase identities. |
| Session and authentication | Configure APP_URL, the matching Sanctum domain, SESSION_LIFETIME, IDENTITY_ATTEMPTS_PER_MINUTE, and IDENTITY_CHALLENGE_MINUTES for the deployment. HTTPS staging sets a Secure, HttpOnly session cookie. Password reset, membership scope changes and deactivation invalidate the affected account’s earlier sessions at the API. |
| Account links | Set IDENTITY_INVITATION_MINUTES, IDENTITY_RESET_MINUTES, IDENTITY_RESET_THROTTLE_SECONDS, and IDENTITY_MIN_PASSWORD_LENGTH through environment configuration. Invitation digests and password reset tokens are stored separately from the links sent to users. |
| Employee roles and extensions | Branch Admins manage Team Leaders and Employees within their own branch. Super Admins manage those roles and Branch Admins across their organization. Set WORKFORCE_EXTENSION_START and WORKFORCE_EXTENSION_END for new allocations. Extension reservations and dated memberships persist across deactivation. Existing extensions are backfilled by the migration. |
| Calling grants | All four roles may call a CRM lead they can access, subject to the account's calling policy. Dialing a number outside a CRM lead requires an explicit per-person **Manual dialing access** grant in Employee management or an explicit bulk setup access point. Grant changes require a reason, are audited, and invalidate the member's earlier session. The organization-level manual dialing switch still applies. |
| Cross-phase handoff | Scope changes and offboarding append a durable workforce event and invalidate protected streams. The governance API manages the second Super Admin and the scoped audit trail. |

See the [revocation and governance runbook](revocation-governance.md) for channel behavior, administrator provisioning, and verification.

## Verify a deployed build

Run the legacy access regression on a disposable stack with fixture sign-in disabled and `IDENTITY_ALLOW_LEGACY_ACTIVATION=true`. The Playwright journey creates an organization and two branches through the operator commands, then uses the browser and API to exercise legacy activation, MFA recovery, branch scope and offboarding. The Firebase release check uses the controlled mailbox journey above.

~~~sh
pnpm --dir web exec playwright install chromium
pnpm --dir web test:e2e tier1.spec.ts
~~~

Set PLAYWRIGHT_BASE_URL and TIER1_MAIL_URL if these differ from the local gateway and test inbox. For a local TLS certificate, set PLAYWRIGHT_ALLOW_SELF_SIGNED=true in the browser test process only. For acceptance against an external relay, use the configured staging domain and controlled mailboxes, and repeat the activation and password reset journeys using the delivered messages.

The CI workflow builds the deployment images, applies migrations to MySQL, and starts Redis, the worker, and SMTP before running this journey. It runs the legacy Phase 0 regression separately after the workforce check.
