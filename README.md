# MY CONNECT

The Laravel API and Next.js workspace support account activation and recovery, administrator MFA, organization structure, employee lifecycle management, live access revocation, and privileged audit. The [Tier 1 handoff](docs/developer-a-tier1-handoff.md) lists each role’s access, local verification, and the next assignments for Developers A and B. See also the [implementation plan](MY-CONNECT-IMPLEMENTATION-PLAN.md), [identity and workforce runbook](docs/identity-workforce.md), and [provider proof record](docs/provider-proof.md).

## Start locally

The [branch CRM guide](docs/branch-crm.md) covers customer search, lead intake, timelines, phone-key configuration and rotation. The [Tier 2 operations guide](docs/tier2-operations.md) covers spreadsheet import, the assignment queue, and privacy requests. The [staging readiness guide](docs/staging-readiness.md) lists the secret-store references, the live checks and the Super Admin sign-offs.

The [Tier 4 workflow plan](docs/tier4-workflow-plan.md) tracks the real-data reminder delivery now underway and the remaining work queue, escalation, calendar, and release phases.

Use Node.js 24 and Docker with the Compose plugin. Run from the project root.

~~~sh
node scripts/init-local.mjs
docker compose build api web
docker compose up -d --no-build
~~~

Open [localhost:8080](http://localhost:8080) after provisioning your first administrator. The runbook explains how to provision an organization and its first teams. The gateway forwards /api/v1, /sanctum/csrf-cookie and /up to Laravel and serves the remaining paths from Next.js. MySQL, Redis, the S3-compatible store, and the SMTP inbox run on the container network. Mail delivered to the local SMTP inbox is visible at [localhost:8025](http://localhost:8025).

When running `pnpm --dir web dev` directly, the frontend on port 3000 forwards API and CSRF requests to `http://127.0.0.1:8080` by default. Start the Compose stack first so that gateway is available. Set `MY_CONNECT_API_PROXY` to a different Laravel gateway URL before starting Next.js if your API runs elsewhere. The frontend alone cannot sign in, load workspaces, or place calls.

The migration service starts with an empty workforce. To rerun the isolated Phase 0 regression, explicitly set PHASE0_DEMO_SESSIONS=true in the local .env, recreate api and web, and run db:seed. Open /demo for the fixture workspace. Its stable identities and reserved phone strings are synthetic.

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

Sessions are same-origin. Mutations fetch /sanctum/csrf-cookie and send the URL-decoded XSRF-TOKEN value in X-XSRF-TOKEN. The separate session cookie is host-only, HttpOnly, SameSite=Lax and Secure on staging. The local fixture sign-in route requires explicit enablement in a local or testing environment.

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

Browser tests use the running local stack. Set PLAYWRIGHT_BASE_URL when using a different local port. Run pnpm --dir web test:e2e tier1.spec.ts for the clean workforce journey, or workspace.spec.ts after enabling the Phase 0 fixture. CI runs the workforce journey before adding fixture data, verifies the infrastructure, and uploads a SHA-tagged staging image archive.

## Staging

The Compose staging profile uses the same verified API and web images, a dedicated MySQL and Redis instance, external private S3-compatible storage and a single HTTPS gateway. A dedicated staging host, its DNS name, and an environment-specific secret store and bucket are required. Provision DNS and ports 80/443 for Caddy certificate issuance. Restrict human access using your organization's staging access controls while keeping certificate validation reachable.

Load the archive from a successful build workflow in a checkout of the same SHA. Copy .env.staging.example to .env.staging, populate it from the staging secret store, and set MY_CONNECT_IMAGE_TAG to the workflow SHA. Configure the authorized staging SMTP relay and sender. Generate a separate Laravel key and service passwords for this environment. Provision a private, encrypted bucket and access limited to its required operations. For AWS S3, keep Block Public Access enabled and use bucket-owner-enforced ownership. The staging configuration defaults the upload ACL to bucket-owner-full-control for compatibility with that ownership mode.

~~~sh
docker load -i staging-images.tar.gz
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml config --quiet
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml up -d --no-build
docker compose -p my-connect-staging --env-file .env.staging -f compose.yaml -f compose.staging.yaml exec --user www-data api php artisan phase0:check
~~~

Check that the dashboard loads over HTTPS, GET /up returns 200, GET /api/v1/capabilities returns demo_sessions: false, and GET /api/v1/me returns 401 with a fresh browser. The hosted staging check requires a provisioned target. Keep provider credentials in environment-specific secret storage once a provider account is provisioned.

## GitHub Pages frontend

Build the public demo with `NEXT_PUBLIC_PAGES_PREVIEW=true pnpm --dir web build` from the repository root. The export is in `web/out`. The default base path is `/MY-CONNECT-WebApplication`. Set `PAGES_BASE_PATH` during the build if the Pages site uses a different path.

Publish the contents of `web/out` and a `.nojekyll` file to the root of the `gh-pages` branch, then select that branch as the Pages publishing source. The public demo works with synthetic records in the browser. Role switching and edits are available during a visit. Reloading resets the sample records, and connected account workflows run through the Laravel deployment.
