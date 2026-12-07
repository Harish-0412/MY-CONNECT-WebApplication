# MY CONNECT

Phase 0 bootstraps the Laravel API, Next.js web workspace, development services, staging build and telephony proof. See the [implementation plan](MY-CONNECT-IMPLEMENTATION-PLAN.md#phase-0-setup-and-provider-feasibility) and the [provider proof record](docs/provider-proof.md).

## Start locally

Use Node.js 24 and Docker with the Compose plugin. Run from the project root.

~~~sh
node scripts/init-local.mjs
docker compose build api web
docker compose up -d --no-build
~~~

Open [localhost:8080](http://localhost:8080). Choose a synthetic identity and use **Preview** for the bundled fixture or **Use API session** to exercise a Laravel session and its server-enforced scope. The gateway exposes a single loopback port. It forwards /api/v1, /sanctum/csrf-cookie and /up to Laravel, and serves the remaining paths from Next.js. MySQL, Redis and the S3-compatible SeaweedFS store run on the container network.

The migration service seeds the local database on startup. Repeat the fixture with db:seed. The seeder uses stable employee and resource IDs and preserves the user IDs and generated credentials on repeat runs. Its data and reserved test phone strings are synthetic.

~~~sh
docker compose exec --user www-data api php artisan db:seed
docker compose exec --user www-data api php artisan phase0:fake-proof
docker compose exec --user www-data api php artisan phase0:check
~~~

The last command checks MySQL, a private S3 object write/read/delete, a worker-processed Redis job and the scheduler heartbeat. Allow up to a minute after startup for the first scheduled run. Use docker compose ps -a and docker compose logs when diagnosing a failed service.

## Shared fixture and contract

| Identity | Workspace | Expected directory |
| --- | --- | --- |
| Anika Rao | Super Admin | All 11 fixture identities across both branches |
| Mira Iyer | Bengaluru Branch Admin | Five Bengaluru identities across both teams |
| Arjun Nair | Bengaluru Intake Team Leader | Three Intake identities, including one offboarded row |
| Neha Menon | Employee | Neha’s own profile |

[The fixture](fixtures/phase0.json) defines Bengaluru and Pune, two teams per branch, two Super Admins, branch and team leads in both branches, and Tara Sen as an offboarded employee. The fake proof shows branch selection on a shared phone, a permitted selected branch, general intake for an unknown caller, branch fallback for a retired endpoint and a synthetic provider voicemail fallback during an app outage. [The fake events](fixtures/fake-events.json) cover the seven feasibility event types.

[OpenAPI](contracts/openapi.yaml) defines identifiers, scope, pagination, session paths, errors and the synthetic event shape. Refresh the generated web types with pnpm --dir web contract. CI checks the result against the committed types.

Sessions are same-origin. Mutations fetch /sanctum/csrf-cookie and send the URL-decoded XSRF-TOKEN value in X-XSRF-TOKEN. The separate session cookie is host-only, HttpOnly, SameSite=Lax and Secure on staging. The local fixture sign-in route requires the local or testing environment and explicit enablement. Staging boots with the fixture sign-in endpoint absent. Real account onboarding, passwords, MFA and access management are Tier 1.

## Verification

~~~sh
npm install --global pnpm@11.25.0
pnpm --dir web install --frozen-lockfile
pnpm --dir web lint
pnpm --dir web typecheck
pnpm --dir web exec playwright install chromium
pnpm --dir web test:e2e
docker build --target ci -f api/Dockerfile -t my-connect-api-ci .
docker run --rm my-connect-api-ci composer lint
docker run --rm my-connect-api-ci composer test
~~~

Browser tests use the running local stack. Set PLAYWRIGHT_BASE_URL when using a different local port. They cover preview and authenticated role journeys, session refresh and sign-out, CSRF rejection, offboarding and mobile keyboard access. CI also builds the runtime images, starts a clean stack, checks the infrastructure and uploads a SHA-tagged staging image archive.

## Staging

The Compose staging profile uses the same verified API and web images, a dedicated MySQL and Redis instance, external private S3-compatible storage and a single HTTPS gateway. A dedicated staging host, its DNS name, and an environment-specific secret store and bucket are required. Provision DNS and ports 80/443 for Caddy certificate issuance. Restrict human access using your organization's staging access controls while keeping certificate validation reachable.

Load the archive from a successful Phase 0 workflow in a checkout of the same SHA. Copy .env.staging.example to .env.staging, populate it from the staging secret store, and set MY_CONNECT_IMAGE_TAG to the workflow SHA. Generate a separate Laravel key and service passwords for this environment. Provision a private, encrypted bucket and access limited to its required operations. For AWS S3, keep Block Public Access enabled and use bucket-owner-enforced ownership. The staging configuration defaults the upload ACL to bucket-owner-full-control for compatibility with that ownership mode.

~~~sh
docker load -i staging-images.tar.gz
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml config --quiet
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml up -d --no-build
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml exec --user www-data api php artisan phase0:check
~~~

Check that the dashboard loads over HTTPS, GET /up returns 200, GET /api/v1/capabilities returns demo_sessions: false, and GET /api/v1/me returns 401 with a fresh browser. The hosted staging check requires a provisioned target. Keep provider credentials in environment-specific secret storage once a provider account is provisioned.
