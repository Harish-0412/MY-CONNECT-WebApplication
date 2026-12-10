"use client";

import { CheckCircle2, Database, Download, FileSpreadsheet, Upload } from "lucide-react";
import { useCallback, useId, useRef, useState, type FormEvent } from "react";
import {
  api,
  ApiError,
  pagesPreview,
  type OrganizationBulkSetupBatch,
  type OrganizationBulkSetupCommitResult,
  type OrganizationBulkSetupInvitation,
  type OrganizationBulkSetupRow,
} from "../lib/api";
import { roleLabels } from "../lib/workspace-labels";
import { message } from "./identity-forms";
import { Feedback, PageControls, usePanel } from "./management-panel";
import styles from "./organization.module.css";

const statusLabels: Record<OrganizationBulkSetupRow["status"], string> = {
  accepted: "New worker",
  update: "Update worker",
  structure_only: "Structure only",
  unchanged: "Unchanged",
  duplicate: "Duplicate",
  rejected: "Rejected",
};

export default function OrganizationBulkSetupPanel({
  onSessionExpired,
  onCommitted,
}: {
  onSessionExpired: () => void;
  onCommitted: () => void;
}) {
  const fileInputId = useId();
  const inputRef = useRef<HTMLInputElement>(null);
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<OrganizationBulkSetupBatch | null>(null);
  const [invitations, setInvitations] = useState<OrganizationBulkSetupInvitation[]>([]);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const loadBatches = useCallback(() => api.organizationBulkSetupBatches(page), [page]);
  const batches = usePanel(loadBatches, onSessionExpired);

  async function handlePreview(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const file = inputRef.current?.files?.[0];
    if (!file) {
      setError("Choose a CSV or XLSX spreadsheet to upload.");
      return;
    }
    const form = new FormData();
    form.set("request_id", crypto.randomUUID());
    form.set("file", file);

    setPending(true);
    setError("");
    setNotice("");
    setInvitations([]);
    try {
      const result = await api.organizationBulkSetupPreview(form);
      setSelected(result);
      setNotice(
        result.replayed
          ? "This spreadsheet upload was already previewed. Review the parsed rows below."
          : "Spreadsheet parsed and validated. Review the branches, departments, teams, roles, restrictions, and access points below, then load into the database.",
      );
      if (inputRef.current) inputRef.current.value = "";
      batches.refresh();
    } catch (cause) {
      if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else setError(message(cause));
    } finally {
      setPending(false);
    }
  }

  async function handleCommit() {
    if (!selected) return;
    setPending(true);
    setError("");
    setNotice("");
    try {
      const result: OrganizationBulkSetupCommitResult = await api.organizationBulkSetupCommit(selected.id);
      setSelected(result);
      setInvitations(result.invitations ?? []);
      const r = result.result;
      setNotice(
        result.replayed
          ? "This batch was already loaded into the database."
          : r
            ? `Loaded into database: ${r.branches_created} branches, ${r.departments_created} departments, ${r.teams_created} teams, ${r.workers_invited} workers invited, ${r.workers_updated} workers updated.`
            : "Organization setup loaded into the database.",
      );
      batches.refresh();
      onCommitted();
    } catch (cause) {
      if (cause instanceof ApiError && (cause.status === 410 || cause.status === 409)) {
        setError(`${message(cause)} Upload the spreadsheet again.`);
        setSelected(null);
      } else if (cause instanceof ApiError && cause.status === 401) {
        onSessionExpired();
      } else {
        setError(message(cause));
      }
    } finally {
      setPending(false);
    }
  }

  function downloadCsvFallback() {
    const header = [
      "branch", "branch_location", "branch_description", "branch_capacity", "branch_admin_email",
      "department", "department_description", "department_leader_email",
      "team", "team_description", "team_capacity", "team_leader_email",
      "worker_name", "worker_email", "role", "call_endpoint", "extension",
      "restrictions", "access_points", "notes",
    ];
    const sample = [
      "Bengaluru Hub", "Bengaluru, India", "South India operations", "40", "mira.iyer@company.test",
      "Customer Intake", "Handles inbound enquiries", "arjun.nair@company.test",
      "Inbound Desk", "Inbound queue", "15", "arjun.nair@company.test",
      "Arjun Nair", "arjun.nair@company.test", "team_leader", "+918047286302", "1001",
      "team_only; no_org_manage; no_crm_import", "workspace.read; directory.read; structure.read; crm.read; crm.assign; schedule.manage; telephony.read; telephony.call",
      "Sample Team Leader",
    ];
    const csv = [header, sample].map((row) => row.map((v) => `"${v.replace(/"/g, '""')}"`).join(",")).join("\n");
    const blob = new Blob(["\uFEFF" + csv], { type: "text/csv;charset=utf-8;" });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = "organization-setup-template.csv";
    link.click();
    URL.revokeObjectURL(url);
  }

  return (
    <section id="bulk-setup" className={styles.bulkCard} aria-labelledby="bulk-setup-title">
      <header className={styles.bulkHead}>
        <div>
          <p className={styles.eyebrow}>Fast workspace provisioning</p>
          <h3 id="bulk-setup-title">
            <FileSpreadsheet size={18} aria-hidden="true" />
            Bulk organization &amp; workforce spreadsheet
          </h3>
          <p className={styles.bulkLede}>
            Upload a CSV or XLSX spreadsheet with all branches, departments, teams, branch admins, team leaders, members,
            roles, restrictions, and access points to provision your entire workspace into the database at once.
          </p>
        </div>
        <div className={styles.bulkTemplateActions}>
          {pagesPreview ? (
            <button type="button" className={styles.quietButton} onClick={downloadCsvFallback}>
              <Download size={15} aria-hidden="true" />
              Download CSV template
            </button>
          ) : (
            <>
              <a className={styles.quietButton} href={api.organizationBulkSetupTemplateUrl("xlsx")} download>
                <Download size={15} aria-hidden="true" />
                XLSX template
              </a>
              <a className={styles.quietButton} href={api.organizationBulkSetupTemplateUrl("csv")} download>
                <Download size={15} aria-hidden="true" />
                CSV template
              </a>
            </>
          )}
        </div>
      </header>

      <div className={styles.bulkColumnsNote}>
        <strong>Included columns:</strong>{" "}
        <code>branch</code>, <code>branch_location</code>, <code>branch_description</code>, <code>branch_capacity</code>,{" "}
        <code>branch_admin_email</code>, <code>department</code>, <code>department_description</code>, <code>department_leader_email</code>,{" "}
        <code>team</code>, <code>team_description</code>, <code>team_capacity</code>, <code>team_leader_email</code>,{" "}
        <code>worker_name</code>, <code>worker_email</code>, <code>role</code>, <code>call_endpoint</code>, <code>extension</code>,{" "}
        <code>restrictions</code>, <code>access_points</code>, <code>notes</code>.
      </div>

      <form className={styles.bulkUploadForm} onSubmit={(event) => void handlePreview(event)}>
        <label className={styles.bulkFileLabel} htmlFor={fileInputId}>
          <span>Spreadsheet file (.xlsx or .csv)</span>
          <input
            ref={inputRef}
            id={fileInputId}
            type="file"
            disabled={pending}
            accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
          />
        </label>
        <button type="submit" className={styles.addButton} disabled={pending}>
          <Upload size={15} aria-hidden="true" />
          {pending ? "Processing…" : "Upload & preview"}
        </button>
      </form>

      <Feedback error={error || batches.error} notice={notice} />

      {selected && (
        <BulkPreviewPanel
          batch={selected}
          invitations={invitations}
          pending={pending}
          onCommit={() => void handleCommit()}
          onSessionExpired={onSessionExpired}
        />
      )}

      {batches.data && batches.data.data.length > 0 && (
        <div className={styles.bulkHistory}>
          <h4>Recent spreadsheet uploads</h4>
          <ul className={styles.bulkBatchList}>
            {batches.data.data.map((batch) => (
              <li key={batch.id}>
                <div>
                  <strong>{batch.filename}</strong>{" "}
                  <span className={styles.bulkStatusTag} data-status={batch.status}>{batch.status}</span>
                  <small>
                    {batch.totals.accepted} new · {batch.totals.update} updates · {batch.totals.structure_only} structure · {batch.totals.rejected} rejected
                  </small>
                </div>
                <button
                  type="button"
                  className={styles.quietButton}
                  onClick={() => { setSelected(batch); setInvitations([]); setError(""); setNotice(""); }}
                >
                  Inspect
                </button>
              </li>
            ))}
          </ul>
          <PageControls meta={batches.data.meta} change={setPage} label="Bulk setup pages" />
        </div>
      )}
    </section>
  );
}

function BulkPreviewPanel({
  batch,
  invitations,
  pending,
  onCommit,
  onSessionExpired,
}: {
  batch: OrganizationBulkSetupBatch;
  invitations: OrganizationBulkSetupInvitation[];
  pending: boolean;
  onCommit: () => void;
  onSessionExpired: () => void;
}) {
  const [page, setPage] = useState(1);
  const loadRows = useCallback(() => api.organizationBulkSetupRows(batch.id, page), [batch.id, page]);
  const rows = usePanel(loadRows, onSessionExpired);
  const actionableCount = batch.totals.accepted + batch.totals.update + batch.totals.structure_only;

  return (
    <div className={styles.bulkPreview} role="region" aria-label="Spreadsheet validation preview">
      <div className={styles.bulkPreviewTop}>
        <div>
          <h4>{batch.filename}</h4>
          {batch.summary && (
            <p className={styles.bulkSummaryLine}>
              Ready plan: {batch.summary.branches_to_create} new branches · {batch.summary.departments_to_create} new departments ·{" "}
              {batch.summary.teams_to_create} new teams · {batch.summary.workers_to_invite} workers to invite ·{" "}
              {batch.summary.workers_to_update} workers to update
            </p>
          )}
        </div>
        {batch.status === "preview" && (
          <button
            type="button"
            className={styles.addButton}
            disabled={pending || actionableCount === 0}
            onClick={onCommit}
          >
            <Database size={15} aria-hidden="true" />
            {pending ? "Loading into database…" : "Load into database"}
          </button>
        )}
      </div>

      <dl className={styles.bulkTotals}>
        <div><dt>Total rows</dt><dd>{batch.totals.total}</dd></div>
        <div><dt>New workers</dt><dd>{batch.totals.accepted}</dd></div>
        <div><dt>Updates</dt><dd>{batch.totals.update}</dd></div>
        <div><dt>Structure only</dt><dd>{batch.totals.structure_only}</dd></div>
        <div><dt>Unchanged</dt><dd>{batch.totals.unchanged}</dd></div>
        <div><dt>Rejected / Dup</dt><dd>{batch.totals.rejected + batch.totals.duplicate}</dd></div>
      </dl>

      {batch.result && (
        <p className={styles.bulkCommittedNote} role="status">
          <CheckCircle2 size={16} aria-hidden="true" />
          Loaded into database: {batch.result.branches_created} branches created ({batch.result.branches_updated} updated),{" "}
          {batch.result.departments_created} departments created, {batch.result.teams_created} teams created,{" "}
          {batch.result.workers_invited} workers invited, {batch.result.workers_updated} workers updated ({batch.result.skipped} skipped).
        </p>
      )}

      {invitations.length > 0 && (
        <div className={styles.bulkInvitations}>
          <strong>Activation links generated ({invitations.length})</strong>
          <ul>
            {invitations.map((invite) => (
              <li key={invite.employee_id}>
                <span>{invite.name} ({invite.email} · {roleLabels[invite.role]})</span>
                <a href={`/activate#token=${encodeURIComponent(invite.invitation_token)}`}>Open activation link</a>
              </li>
            ))}
          </ul>
        </div>
      )}

      <Feedback error={rows.error} notice="" />

      {rows.data && rows.data.data.length > 0 && (
        <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Parsed spreadsheet rows">
          <table className={styles.memberTable}>
            <thead>
              <tr>
                <th scope="col">Row</th>
                <th scope="col">Status</th>
                <th scope="col">Branch / Dept / Team</th>
                <th scope="col">Worker &amp; Role</th>
                <th scope="col">Access points &amp; Endpoint</th>
                <th scope="col">Restrictions / Messages</th>
              </tr>
            </thead>
            <tbody>
              {rows.data.data.map((row) => (
                <tr key={row.id}>
                  <td>{row.row_number}</td>
                  <td>
                    <span className={styles.bulkRowStatus} data-status={row.status}>
                      {statusLabels[row.status]}
                    </span>
                  </td>
                  <td>
                    {row.payload ? (
                      <div className={styles.bulkCellStack}>
                        <strong>{row.payload.branch || "Organization-wide"}</strong>
                        {row.payload.department && <small>Dept: {row.payload.department}</small>}
                        {row.payload.team && <small>Team: {row.payload.team}</small>}
                      </div>
                    ) : "—"}
                  </td>
                  <td>
                    {row.payload?.worker_name ? (
                      <div className={styles.bulkCellStack}>
                        <strong>{row.payload.worker_name}</strong>
                        <small>{row.payload.worker_email}</small>
                        {row.payload.role && <span className={styles.roleBadge}>{roleLabels[row.payload.role]}</span>}
                      </div>
                    ) : (
                      <small>Structure row</small>
                    )}
                  </td>
                  <td>
                    {row.payload ? (
                      <div className={styles.bulkCellStack}>
                        {row.payload.call_endpoint && <small>Endpoint: {row.payload.call_endpoint}</small>}
                        {row.payload.extension && <small>Ext: {row.payload.extension}</small>}
                        {row.payload.access_points && row.payload.access_points.length > 0 && (
                          <small title={row.payload.access_points.join(", ")}>
                            {row.payload.access_points.length} access points ({row.payload.access_points.slice(0, 3).join(", ")}
                            {row.payload.access_points.length > 3 ? "…" : ""})
                          </small>
                        )}
                      </div>
                    ) : "—"}
                  </td>
                  <td>
                    <div className={styles.bulkCellStack}>
                      {row.payload?.restrictions?.summary && <small>{row.payload.restrictions.summary}</small>}
                      {row.errors.length > 0 && (
                        <small className={styles.bulkRowError}>{row.errors.join(" ")}</small>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {rows.data && <PageControls meta={rows.data.meta} change={setPage} label="Preview row pages" />}
    </div>
  );
}
