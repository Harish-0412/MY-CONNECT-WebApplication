# Branch customers and leads

Open **Customer directory** in the signed-in workspace. A Super Admin can open an enquiry in any branch of the organization. A Branch Admin can do so in their own branch. Choose an active employee or team leader as the initial owner, or leave the enquiry with branch intake. Opening an existing customer and selecting **Add enquiry** records another lead for that person.

Administrators manage catalogs in **CRM settings**. Start with an initial stage, add other stages, then edit each stage to choose its allowed next stages. Configure a note requirement on dispositions as needed. An archived item stays visible in historical lead attribution. The import handoff documents branch scope, catalog IDs, validation and retry behavior. [CRM import rules](crm-import-rules.md)

The directory, customer profile, lead detail and timeline all use the same lead visibility rule. Team Leaders see their team’s leads. Employees see their own leads in their current team and branch. A customer with enquiries in two teams can therefore have a different visible history for each reader. Administrators can append notes. Each intake and note submission has a request ID to protect against duplicate writes on retry. [Contract](../contracts/openapi.yaml) · [Scope tests](../api/tests/Feature/BranchCrmTest.php)

## Private phone storage

New contacts require a phone number and a two-letter country code. The API normalizes the number to E.164 using libphonenumber and encrypts it with the application encrypter. It stores a separate HMAC-SHA-256 digest keyed by a managed secret and scoped to the organization. Two people can share a number, and two branches can register separate contacts independently. Public responses contain branch contact and lead identifiers. Phone-index matches, identifiers, digests and callable numbers stay inside the service.

Fresh local configurations generate a dedicated key through `node scripts/init-local.mjs`. For an existing environment, provision `CRM_PHONE_INDEX_KEY` as base64 encoding of 32 random bytes in its secret store and set `CRM_PHONE_INDEX_VERSION=1`. Contact creation requires a configured key. Access to existing CRM views uses the session permissions.

To rotate, provision a new key, increment the version, and deploy the same pair to all writers. Run the following command for each organization using its existing application encryption key. The command locks that organization, reindexes encrypted contacts and removes unreferenced index entries. A second run reports zero updates. Branch contact and lead IDs remain stable.

~~~sh
php artisan crm:reindex-phones <organization_id>
~~~

## Acceptance

The GitHub Actions workflow deploys the staging Compose configuration and HTTPS gateway on a disposable runner using MySQL, Redis and a test SMTP inbox. The browser suite edits a branch, checks a cross-branch read, recovers a stale employee form, recovers two distinct Super Admin sessions, and observes revocation through an open stream. It also opens a branch enquiry, adds a note and reads the timeline as its assigned employee. The job summary identifies the tested commit. A long-lived pilot host and its external mail relay require their own delivery evidence. [Workflow](../.github/workflows/phase0.yml) · [Browser journeys](../web/e2e/tier1.spec.ts)
