# Tier 2 operations: import, assignment and privacy

These features complete the Tier 2 CRM scope. They use the same session, branch scope and audit rules as the rest of the workspace. Every rule is enforced in the API. The web screens only present the result.

## Spreadsheet import

Open **Spreadsheet import** in the workspace. Choose a branch, then a CSV or XLSX file.

- Required columns: `title`, `name`, `phone`, `country`.
- Optional columns: `owner_email`, `stage`, `source`, `campaign`, `reference`, and any custom field label from the branch catalog.
- Stage, source and campaign cells use the active catalog labels in that branch.
- `owner_email` must match an active employee in the same branch.
- A CSV delimiter can be a comma, semicolon or tab.
- The file is read in memory. It is not stored.

The preview shows a row count and a result for each row. Commit creates the accepted rows. Repeating the commit returns the stored result and creates no records. A preview expires after `CRM_IMPORT_EXPIRY_HOURS`.

Row rules:

| Case | Result |
| --- | --- |
| Same row content twice in one file | The later row is a duplicate and is skipped. |
| Same phone and same name, new title | A new enquiry on the existing branch contact. |
| Same phone, different name, or several local contacts | Review. Open the enquiry by hand to choose the person. |
| Phone matches only another branch | Treated as a new local contact. No cross-branch signal appears. |
| Phone has an active privacy suppression | Rejected with a generic privacy reason. |
| Invalid phone, unknown catalog label, missing required cell | Rejected with the field reason. |
| XLSX cell holds a formula, or a cell starts with `=` or `@` | Rejected. Re-save the value as text. |
| Same `reference` in the branch with different content | Review. The reference already belongs to another enquiry. |

The rejected-row download is CSV with a leading apostrophe on formula-prone values, so a spreadsheet app shows text.

Limits and expiry come from `CRM_IMPORT_MAX_BYTES`, `CRM_IMPORT_MAX_ROWS` and `CRM_IMPORT_EXPIRY_HOURS`.

### Local upload setting

The Windows PHP build can have no writable upload directory. A multipart request then fails before the app starts. Start the API with a writable temporary folder:

~~~sh
mkdir -p api/storage/framework/upload-tmp
cd api && php -d upload_tmp_dir="$(pwd)/storage/framework/upload-tmp" \
  -S 127.0.0.1:8000 -t public public/index.php
~~~

On Linux, `php artisan serve` uses the system temporary folder. No change is needed.

## Assignment queue

Open **Assignment queue**. It lists enquiries with no owner in your scope. Select rows, then:

- **Assign selected** moves them to one active employee in the same branch, or back to the branch queue when no employee is chosen.
- **Round robin** distributes them in turn across the eligible employees of the branch. The position is stored per branch and team.

Team Leaders see only their team's intake queue. Their owner list, manual assignment, and round robin pool are restricted to that team, including for direct API requests. They cannot return work to the branch queue. Branch Admins can assign within their branch; Super Admins can assign within their organization. A requested `team_id` must belong to the selected branch and the signed-in manager's scope.

Each row sends its lead version. A lead changed by another person returns a conflict, and the queue reloads. Every move writes an assignment row with the branch, team, employee, previous owner, actor, rule and time. The lead timeline records the change.

When an employee is offboarded, their open enquiries return to the branch queue in the same transaction. The assignment history keeps the earlier owner.

## Privacy requests

Open **Privacy requests** to record and review a request.

| Kind | Fulfilment effect |
| --- | --- |
| `opt_out` | Suppress the number in the organization. Set linked contact preferences to opted out. |
| `withdrawal` | Suppress the number and withdraw the linked preferences. |
| `erasure` | Suppress the number, replace the contact name with "Erased contact", mark the contact erased, and withdraw preferences. |
| `correction`, `access` | Record the decision. Apply the change or supply the copy by hand. |

The request moves `received` → `verifying` → `approved` → `fulfilled`. A request can be rejected at `received` or `verifying`. A rejection needs a reason. Each step checks the current revision and writes an event.

Fulfilment can be placed under a lawful retention hold. A hold needs a reason and does not suppress the number.

Suppressed numbers block a later import in that organization. A Tier 3 call admission check can use the same lookup through `App\Crm\PrivacyCases::suppressed`.

Each contact profile shows its preferences per channel and purpose. An administrator can record a preference with a source and evidence.

The review due date uses `CRM_PRIVACY_SLA_DAYS`.

## Checks

~~~sh
cd api && php artisan test --filter=Tier2OperationsTest
cd web && pnpm typecheck && pnpm lint
~~~

The test covers CSV and XLSX parsing, formula rejection, duplicate rows, repeat enquiries, cross-branch isolation, idempotent commit, stale versions, round robin, offboarding release, preferences, suppression and erasure.
