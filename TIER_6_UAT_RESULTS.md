# Tier 6 UAT results

Date: 2026-12-11  
Environment: **BLOCKED — no isolated staging URL, pilot accounts, or browser-test dependencies were supplied.** All records below use synthetic data only when this plan is run.

## Execution protocol

1. Deploy the approved build to isolated staging and seed two branches, two teams per branch, and synthetic contacts only.
2. Record the test account, build SHA, browser/version, timestamp, screenshots or request IDs, and defect ID in the evidence column.
3. Run each API denial check in a separate authenticated browser context. Do not place real calls, upload real customer data, or open real recordings.
4. Mark a row PASS only after its actual result and evidence are entered. A blocked row is not a pass.

| ID | Role | Preconditions | Steps | Expected result | Actual result | Status | Evidence / defect |
| --- | --- | --- | --- | --- | --- | --- | --- |
| SA-01 | Super Admin | Org with two synthetic branches; verified account | Open organization, workforce, CRM, reports, telephony, audit, privacy, and exports | Organization-wide data is visible; recording/export actions require authorization and are audited | Not executed | BLOCKED | Needs staging pilot account |
| BA-01 | Branch Admin | Branch A admin and Branch B data | Manage Branch A workforce, import/assign synthetic leads, inspect calls/follow-ups/reports; try Branch B URLs and API IDs | Branch A succeeds; Branch B is hidden or returns 403/404 | Not executed | BLOCKED | Needs staging pilot account |
| TL-01 | Team Leader | Team A and Team B in same branch | Inspect Team A availability, allocate leads, supervise dispositions/follow-ups/reports; try Team B records | Assigned team succeeds; other team is denied | Not executed | BLOCKED | Needs staging pilot account |
| EMP-01 | Employee | Assigned synthetic lead and pending disposition | Open dashboard, call workspace, personal history/follow-ups/performance; save required disposition; try another employee's lead/recording | Personal work succeeds; required fields are enforced; other records/recordings are denied | Not executed | BLOCKED | Needs staging pilot account |

## Accessibility walkthrough

Run each item on sign-in, workspace/calling, imports, privacy, reports, and modal dialogs at 200% zoom and a narrow viewport. Use keyboard only (Tab, Shift+Tab, Enter, Space, Escape) and a screen reader where available.

| Check | Expected result | Actual result | Status | Evidence / limitation |
| --- | --- | --- | --- | --- |
| Keyboard navigation and visible focus | No keyboard trap; focus order is meaningful and focus is visible | Not executed | BLOCKED | Needs running staging UI |
| Headings, labels, validation and control names | One logical heading hierarchy; every input has a label/description; errors are announced | Not executed | BLOCKED | Needs running staging UI and screen reader |
| Status, tables and loading/error/empty states | Status is text as well as color; tables have headers; states are announced | Not executed | BLOCKED | Needs running staging UI |
| Modal focus management | Focus moves into dialog, remains contained, restores to trigger, Escape behaves safely | Not executed | BLOCKED | Needs running staging UI |
| Contrast, responsive layout and text scaling | WCAG contrast is checked with tooling; no lost controls or horizontal clipping at 200% | Not executed | BLOCKED | Needs running staging UI |

## Privacy and consent walkthrough

| Check | Expected result | Actual result | Status | Evidence / policy decision needed |
| --- | --- | --- | --- | --- |
| Preferences and consent | Authorized users see scoped preference/evidence; suppressed contacts cannot be called | Not executed | BLOCKED | Approved consent policy and staging data required |
| Recording notice and eligibility | UI reflects backend eligibility; no recording is claimed available before processing | Not executed | BLOCKED | Approved recording notice/eligibility policy and provider sandbox required |
| Privacy request lifecycle | Intake → verification → approval → fulfilment is auditable; confirmations reflect the returned backend state | Not executed | BLOCKED | Responsible organization must approve policy wording |
| Erasure, holds and restoration | Hold prevents deletion; completed erasure is reflected in storage/provider/cache/export checks; restored data reapplies outstanding erasures before access | Not executed | BLOCKED | Isolated restore environment and approved deletion procedure required |

## Reproducible automated checks

| Command | Environment | Expected result | Actual result | Status |
| --- | --- | --- | --- | --- |
| `composer install --working-dir=api && php api/artisan test --filter='TelephonyCoreTest|Tier2OperationsTest'` | Isolated CI/staging clone | Security regression tests pass | Not run: Composer/PHP dependencies unavailable in this workspace | BLOCKED |
| `pnpm --dir web lint && pnpm --dir web typecheck && pnpm --dir web test:e2e` | Isolated CI/staging clone | UI and browser checks pass | Not run: pnpm/node_modules unavailable in this workspace | BLOCKED |

No role has completed UAT. This document is a reproducible plan, not evidence of acceptance.
