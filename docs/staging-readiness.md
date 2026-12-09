# Staging readiness

This page answers where the staging gateway, the Exotel sandbox, the test numbers, the database and storage secrets, and the Super Admin sign-offs live. It also explains the live check that reads them.

The repository holds names and locations only. It holds no credential values. A value is either set in the approved secret store and loaded into the environment, or it is absent. The readiness screen shows which one it is.

## Where each reference comes from

| Reference | Environment names | Where the owner gets it | Live check |
| --- | --- | --- | --- |
| Staging gateway and deployment access | `READINESS_GATEWAY_URL` (plus the deployment platform login) | The organization's deployment owner, in the platform's environment or secret setting. | `GET <gateway>/up` must answer 2xx. |
| Exotel sandbox account | `TELEPHONY_PROVIDER=exotel`, `EXOTEL_SUBDOMAIN`, `EXOTEL_ACCOUNT_SID`, `EXOTEL_API_KEY`, `EXOTEL_API_TOKEN` | The Exotel dashboard for the non-production account. The key and token are the API credentials for that account. | `GET /v1/Accounts/{sid}` with basic auth must answer 2xx. |
| Two approved test numbers | `EXOTEL_TEST_NUMBERS` as a comma-separated list | The ExoPhones assigned to the sandbox account and approved by the Super Admin. | Each number must appear in the account's `IncomingPhoneNumbers` list. A missing number is reported masked. |
| Database references | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` or `DB_URL` | The managed database project, or the Supabase project when Postgres is used. | `select 1`, plus a count of applied migrations against the files. |
| Private recording storage | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_ENDPOINT` | The object storage project, or the Supabase storage S3 credentials. | Write, read and delete one probe object, then check the object is not public. |
| Staging mail relay | `MAIL_HOST`, `MAIL_PORT`, `MAIL_FROM_ADDRESS` | The relay the deployment owner approved for the walkthrough. | Reported as a reference state. Invitation and recovery delivery is covered by the staging walkthrough. |
| Super Admin routing and privacy sign-off | No environment value | Recorded in the product by a Super Admin. | The latest recorded decision for each scope must be `approved`. |

The project lists Exotel first and Plivo as the alternate. Set `TELEPHONY_PROVIDER` to the provider in use. A value other than `exotel` makes the provider checks report a missing reference. That is deliberate: the report never claims a provider that is not wired.

Supabase is not a separate integration in this application. When the organization uses it, its Postgres connection string goes into the database names above and its storage S3 credentials go into the storage names above. The application does not read a Supabase-specific key.

Do not add these values to a file in the repository. Put them in the approved secret store and load them into the staging environment.

## The live check

`GET /api/v1/readiness` returns the reference list, the last run and the recorded decisions. `POST /api/v1/readiness/runs` runs the checks now and stores the evidence. Both need `governance.manage`, which the Super Admin role has.

Each run stores one row per check with its status, its detail, its latency and its time. Nothing in the run is written by hand. A check reads the live value, calls the real endpoint, and stores what came back. Secrets are removed from the stored detail.

| Status | Meaning |
| --- | --- |
| `pass` | The live call answered and the value is correct. |
| `fail` | The live call answered with a problem, or the value is wrong. |
| `missing` | The reference or the sign-off is absent. |

A run is `ready` only when every check passes. It is `blocked` while any check fails or is missing. The screen keeps the last run, so a later run does not erase the evidence of an earlier one.

## Sign-off

A Super Admin records a decision from the readiness screen. The decision stores the scope (`routing` or `privacy`), the decision, a reference to the approval document, an optional note, the approver and the time. A later decision for the same scope replaces the earlier one as the current state. The earlier rows stay for the audit.

The two scopes are:

- **routing**: branch routing and callback ownership for the two approved numbers.
- **privacy**: privacy fulfilment, including notice, recording use, retention and erasure.

The automated tests prove the code path. They do not replace the Super Admin decision. A run shows `pass` for a scope only after a Super Admin records `approved`.

## What is still open

These items need account-level access that the repository does not have:

1. The staging gateway URL and the deployment login.
2. The Exotel sandbox account, its API key and token, and the two approved ExoPhones.
3. The database and object storage credentials for the staging project.
4. The Super Admin decisions for routing and privacy.

Until an owner supplies them, the readiness screen reports them as missing. It never substitutes a sample value.
