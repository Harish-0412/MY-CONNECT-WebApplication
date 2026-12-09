# CRM import rules and catalog contract

These are the working rules for T2-02 and the implementation contract for T2-03. Branch Admins use their assigned branch. Super Admins choose an authorized branch for every batch.

| Case | Preview and commit rule |
| --- | --- |
| Same batch retried | Use the original branch-scoped batch ID and stable row IDs. Re-running preview creates no contacts or leads. Replaying commit returns the original result and creates no additional leads. |
| Duplicate rows in a file | Normalize whitespace and the phone before comparison. Flag exact repeated rows within the batch and allow one copy by default. A stable upstream enquiry reference, where supplied, identifies the same enquiry within its branch and source. A reused reference with different content requires review. |
| Repeat enquiry | A new confirmed enquiry creates a separate lead under the existing branch contact. Use an explicit local contact ID or a reviewer-confirmed match. A phone-and-name candidate can speed review, while a new upstream enquiry reference can distinguish repeat business from a retry. |
| Phone shared in the same branch | If a normalized phone has several local contacts, require the reviewer to select a local contact, explicitly create a separate contact, or skip the row. Apply the same review when a single phone match has a different name. A phone number is a contact point and never merges people by itself. |
| Phone shared across branches | Match review, counts, errors, downloads and identifiers are branch-local. A row with only an out-of-branch match behaves exactly like a row with no local match. The private organization phone index is used internally. |
| Invalid or incomplete data | Require a lead title and a resolved local contact, or a new contact name, phone and ISO two-letter country. Normalize to E.164. Validate file type, size, row limits, header mapping and field values. Reject XLSX formula cells even if a cached value exists. Retain row numbers and field errors in preview. |
| Preview no longer current | Recheck branch access, contact choice, row idempotency and the catalog version at commit. If the catalog changed, refresh the preview before committing the affected batch. |

## Settings branches can change

Super Admins own shared stages, permitted transitions and dispositions. Branches inherit these settings. Super Admins can also publish shared sources, campaigns and custom fields. Branch Admins can create, edit and archive their own sources, campaigns and custom fields. Local entries have their own IDs and coexist with shared entries. Organization-wide entries and other branches’ entries require Super Admin access to change.

## Developer B handoff

Fetch `GET /api/v1/crm/catalog?branch_id=<id>` with an authorized administrator. The result includes `items` and an opaque `version`. Each item has an ID, kind, revision, label, branch scope, archive state and kind-specific options. Map spreadsheet labels explicitly to IDs during preview. Duplicate labels across scopes need user selection, and IDs are authoritative. Store the selected IDs and the catalog version with the preview.

Pass `stage_id`, `source_id`, `campaign_id`, `custom_fields` keyed by catalog ID, and `catalog_version` to the shared `App\Crm\LeadCatalog::intake` validation at preview and again at commit. The worker must supply the authorized organization and branch and call the service in the same organization-locked transaction as the commit. Use its returned attribution snapshot when inserting the lead. The HTTP intake path uses the same service.

- When stages are configured, select an active initial stage for a new lead. With exactly one active initial stage, the service can select it when the mapping omits a stage. Dispositions belong to updates, and a stage change must follow a configured transition.
- A source or campaign is optional. A supplied ID must be active and visible to the target branch and match the expected kind.
- Active required custom fields must have values. Send JSON strings for text and dates, JSON integers or numbers for numeric fields, JSON booleans for checkboxes, and an exact configured option string for a choice. Dates use YYYY-MM-DD. Empty optional cells should be omitted. Reject unresolved and archived IDs.
- A changed catalog version returns HTTP 409 on manual intake and should trigger refresh of the import preview. Field errors return HTTP 422. Use the same selected catalog version for all rows in a commit.

The browser uses the stable IDs for selection. Stored lead attribution preserves each selected label, revision and field definition at the time of use. Stage and disposition changes append an event to the lead timeline.

## T2-03 import endpoints

1. POST multipart form data to `/api/v1/crm/imports` with `branch_id`, a client-generated UUID `request_id`, and `file`. Use the same UUID and unchanged file and mapping to recover a submission. Include `columns` as a JSON object mapping destination keys to headers when the file uses different header names.
2. Poll `GET /api/v1/crm/imports/{id}?page=1` for `queued`, `ready`, `failed`, or `committed`. The ready response exposes 50 preview rows per page with record numbers, errors and up to 25 same-branch candidates. Invalid and duplicate rows are skipped automatically.
3. POST `revision` and optional `decisions` to `/api/v1/crm/imports/{id}/commit`. Each decision contains the preview `row` and an `action`. Use `use_contact` with `contact_id`, `reuse_row` with `contact_row` when the new contact came from an earlier row this batch, `create` for a separate contact, or `skip`. Conflicting source references require review and must be skipped or corrected in another upload. The response includes the result counts and created lead IDs. Retrying a committed batch with the same revision returns the saved result.
4. After a 409 from catalog changes, POST the current `revision` to `/api/v1/crm/imports/{id}/preview` to queue a fresh preview. Commit with the returned preview revision. Private source files and preview rows are eligible for hourly cleanup after 24 hours. Committed batches retain their result.

Default headers are `title`, `contact_id`, `name`, `phone`, `country`, `reference`, `stage_id`, `source_id`, and `campaign_id`. Use `field:<catalog ID>` for custom fields. A file may use a subset of these headers as long as it provides title and a contact ID or title, name, phone, and country. Use UTF-8 CSV or an XLSX workbook with one sheet. Limits are 2 MiB uploaded, 8 MiB expanded for XLSX, 128 columns, and 1,000 data rows. Use ISO text dates and preserve significant phone digits in text cells. [API contract](../contracts/openapi.yaml)

Acceptance fixtures should cover duplicate rows, retries after interruption, repeat enquiries with distinct references, explicit same-branch shared-phone choices, identical numbers across branches, and a catalog change between preview and commit. [Tier 2 plan](../MY-CONNECT-IMPLEMENTATION-PLAN.md#tier-2-crm-and-lead-operations) · [API contract](../contracts/openapi.yaml)
