# Firebase session 401 diagnostic report

Date: 2026-12-11  
Scope: read-only investigation. No application code, authentication behavior, or deployed configuration was changed.

## Finding

The frontend sign-in flow obtains a Firebase ID token and sends it in the API's expected JSON field. It does **not** send that token in an `Authorization` header, and it should not: this endpoint is explicitly designed to accept `id_token` in its request body.

The source-proven configuration defect is that the browser Firebase project is hard-coded while the Laravel Firebase project/API-key configuration is runtime-configurable, but the Compose API environment does not pass the required `FIREBASE_PROJECT_ID` or `FIREBASE_WEB_API_KEY` variables. Consequently, a deployment configured for any Firebase project other than the source defaults produces a token whose `iss` and `aud` claims do not match Laravel's configured project and Laravel returns 401 before calling Firebase.

There is an additional diagnostic limitation: all 401s are deliberately normalized to the same `UNAUTHENTICATED` response. Without the deployed API configuration and a redacted Firebase Identity Toolkit response, the exact runtime branch cannot be distinguished between:

1. token claim mismatch/expiry/malformed token; or
2. Firebase Identity Toolkit rejecting the token or API key.

It would be incorrect to claim which of those two branches occurred solely from the browser's `401 Unauthorized` status.

## Frontend request flow

1. The sign-in form calls Firebase client authentication with `signInWithEmailAndPassword` at [firebase-access.tsx](web/src/components/firebase-access.tsx:200).
2. On Firebase success, `continueWith` checks `user.emailVerified`, then calls `user.getIdToken(true)` at [firebase-access.tsx](web/src/components/firebase-access.tsx:71). A Firebase authentication failure would throw before the Laravel request.
3. `continueWith` calls `api.firebaseSession(idToken)` at [firebase-access.tsx](web/src/components/firebase-access.tsx:78).
4. `api.firebaseSession` POSTs `{ id_token: idToken }` to `/api/v1/identity/firebase/session` at [api.ts](web/src/lib/api.ts:655). `mutate` adds `Content-Type: application/json`, fetches the Sanctum CSRF cookie, and includes `X-XSRF-TOKEN`; it uses same-origin cookies at [api.ts](web/src/lib/api.ts:269) and [api.ts](web/src/lib/api.ts:277).

Conclusion: the token field name and request location agree with the backend. An `Authorization: Bearer` header is neither expected nor required for this pre-session endpoint.

## Backend verification flow

1. The public, throttled route maps to `RegistrationController::session`, not to an authenticated-session route: [api.php](api/routes/api.php:38)–[api.php](api/routes/api.php:42).
2. `RegistrationController::firebase` requires a browser session/CSRF context, validates `id_token` as a required string, and calls `FirebaseIdentity::fromToken` at [RegistrationController.php](api/app/Http/Controllers/RegistrationController.php:65).
3. `FirebaseIdentity::fromToken` performs local JWT-shape/claim checks. It requires three JWT segments; then requires `iss = https://securetoken.google.com/{FIREBASE_PROJECT_ID}`, `aud = {FIREBASE_PROJECT_ID}`, an unexpired token, valid subject/email, and valid timestamps. Any failure is a 401 at [FirebaseIdentity.php](api/app/Identity/FirebaseIdentity.php:19)–[FirebaseIdentity.php](api/app/Identity/FirebaseIdentity.php:38).
4. It then sends the token to Firebase Identity Toolkit's `accounts:lookup` endpoint using Laravel's `firebase.web_api_key` at [FirebaseIdentity.php](api/app/Identity/FirebaseIdentity.php:45). A non-successful Firebase response causes the account to be null, which returns 401 at [FirebaseIdentity.php](api/app/Identity/FirebaseIdentity.php:50).
5. Only after that verification succeeds does `RegistrationController::session` locate the local user and open/refresh the Laravel browser session at [RegistrationController.php](api/app/Http/Controllers/RegistrationController.php:19)–[RegistrationController.php](api/app/Http/Controllers/RegistrationController.php:36) and [RegistrationController.php](api/app/Http/Controllers/RegistrationController.php:73)–[RegistrationController.php](api/app/Http/Controllers/RegistrationController.php:93).

`RequireIdentitySession` is not involved in this initial endpoint; it protects subsequent routes only ([RequireIdentitySession.php](api/app/Http/Middleware/RequireIdentitySession.php:15)). Therefore, a missing Laravel session is not the reason for this endpoint's 401 (a missing CSRF/session context would be 419 at `RegistrationController.php:67`).

## Root cause and relevant configuration problem

### Confirmed deployment/configuration defect

- The browser always initializes Firebase with a fixed project configuration at [firebase.ts](web/src/lib/firebase.ts:6)–[firebase.ts](web/src/lib/firebase.ts:15).
- Laravel reads its project ID and Identity Toolkit API key from `FIREBASE_PROJECT_ID` and `FIREBASE_WEB_API_KEY`, with source-code fallbacks at [firebase.php](api/config/firebase.php:4)–[firebase.php](api/config/firebase.php:7).
- Neither variable is documented in `.env.example` or `.env.staging.example`; only FCM-specific variables are present.
- The base Compose API environment passes only `FIREBASE_VAPID_KEY`, `FIREBASE_SERVICE_ACCOUNT_JSON`, and `FIREBASE_CREDENTIALS_PATH` at [compose.yaml](compose.yaml:58)–[compose.yaml](compose.yaml:61). It does not pass `FIREBASE_PROJECT_ID` or `FIREBASE_WEB_API_KEY`.
- The staging overlay likewise omits those two variables at [compose.staging.yaml](compose.staging.yaml:1)–[compose.staging.yaml:33].

If the deployed Firebase browser project differs from Laravel's fallback project, the local `iss`/`aud` condition necessarily fails at `FirebaseIdentity.php:28` and the observed 401 results. This is the concrete code/configuration mismatch to correct.

### Important secondary cause to verify

Laravel uses the same **web API key** for a server-side Identity Toolkit lookup. If that key is deleted, belongs to a different Firebase project, has the Identity Toolkit API disabled, or has browser-only/referrer restrictions that reject a server-origin request, Firebase responds unsuccessfully and Laravel deliberately turns it into the same 401 at `FirebaseIdentity.php:50`.

No Firebase Admin SDK/token-verifier is present in this repository. The configured FCM service-account values are used for messaging, not for `FirebaseIdentity::fromToken`; see [firebase.php](api/config/firebase.php:8)–[firebase.php](api/config/firebase.php:13). This is not a missing Laravel middleware issue.

## Why the browser message is not specific

The application exception response maps every API 401 to `UNAUTHENTICATED` / “Sign in to continue” in [bootstrap/app.php](api/bootstrap/app.php:35)–[bootstrap/app.php](api/bootstrap/app.php:64). It intentionally removes the original abort message. As a result, the network status alone cannot distinguish missing/malformed/expired/wrong-project tokens from an unsuccessful server-side Firebase lookup.

## Minimal required fix

No login-page or authentication-architecture change is needed.

1. In the approved secret/configuration store, define `FIREBASE_PROJECT_ID` and `FIREBASE_WEB_API_KEY` for the exact Firebase project used by the browser. Do not put their values in source control or in this report.
2. Pass both variables to every Laravel service that may verify identity (`migrate`, `api`, `worker`, `realtime`, and `scheduler`) through the shared API Compose environment. Document their names in `.env.example` and `.env.staging.example` with blank values.
3. Keep the frontend Firebase configuration and the Laravel project ID aligned. Prefer a single deployment configuration source rather than changing only one side.
4. Verify in Google Cloud/Firebase that the server-side Identity Toolkit lookup is permitted for the configured key and that the Identity Toolkit/Identity Platform API is enabled. Do not relax token checks or turn off key restrictions broadly.
5. Restart/redeploy the Laravel containers after configuration changes so cached configuration is rebuilt.

## How to test safely

Use a non-production Firebase account and an isolated staging environment.

1. In browser DevTools, sign in and confirm `signInWithEmailAndPassword` resolves. Confirm the following request body contains a non-empty `id_token`; do not copy the token into tickets or logs.
2. Confirm the request is `POST /api/v1/identity/firebase/session`, has JSON content type and `X-XSRF-TOKEN`, and receives a 200 response with an expected state (`authenticated` or `onboarding`).
3. From the API container, inspect only configuration presence/equality metadata (project ID name/value may be compared internally; never print API-key values). Confirm Laravel's configured project ID matches the token's expected Firebase project.
4. Exercise an intentionally expired token in a dedicated test and confirm it receives 401; then sign in again and confirm a freshly minted token succeeds.
5. Add/execute a regression test with a token whose `iss`/`aud` belong to a different project. The existing test already models this denial at [FirebaseOnboardingTest.php](api/tests/Feature/FirebaseOnboardingTest.php:38)–[FirebaseOnboardingTest.php](api/tests/Feature/FirebaseOnboardingTest.php:57).

## Evidence and limitations

This workspace has no running API dependency installation or accessible deployed container/configuration, so live Firebase lookup, token-claim comparison, and API logs were not inspected. The conclusions above are source-level evidence. Obtain a redacted staging request ID plus server-side Firebase response category to identify which of the two guarded 401 branches was taken in the reported live failure.
