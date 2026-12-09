"use client";

import { useCallback, useRef, useState, type FormEvent } from "react";
import { api, ApiError, type CrmImportBatch, type CrmImportRow } from "../lib/api";
import { message } from "./identity-forms";
import { Feedback, PageControls, usePanel } from "./management-panel";

export default function Imports({ ownBranch, onSessionExpired }: { ownBranch: string | null; onSessionExpired: () => void }) {
  const options = usePanel(api.workforceOptions, onSessionExpired);
  const [branch, setBranch] = useState(ownBranch ?? "");
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<CrmImportBatch | null>(null);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const input = useRef<HTMLInputElement>(null);
  const scoped = branch || ownBranch || options.data?.branches[0]?.id || "";
  const load = useCallback(() => api.imports(page, scoped), [page, scoped]);
  const batches = usePanel(load, onSessionExpired);

  async function preview(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const file = input.current?.files?.[0];
    if (!file || !scoped) {
      setError(!file ? "Choose a CSV or XLSX file." : "Choose the branch that owns this file.");
      return;
    }
    const form = new FormData();
    form.set("branch_id", scoped);
    form.set("request_id", crypto.randomUUID());
    form.set("file", file);
    setPending(true);
    setError("");
    setNotice("");
    try {
      const result = await api.importPreview(form);
      setSelected(result);
      setNotice(result.replayed ? "This upload was already previewed. Read the stored result." : "Preview ready. Review the rows before you commit.");
      if (input.current) input.current.value = "";
      batches.refresh();
    } catch (cause) {
      if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else setError(message(cause));
    } finally {
      setPending(false);
    }
  }

  async function commit() {
    if (!selected) return;
    setPending(true);
    setError("");
    try {
      const result = await api.importCommit(selected.id);
      setSelected({ ...selected, ...result });
      setNotice(result.replayed
        ? "This batch was already committed. The stored counts are shown."
        : `Import committed. ${result.leads} ${plural(result.leads, "enquiry", "enquiries")} and ${result.contacts} ${plural(result.contacts, "contact", "contacts")} created.`);
      batches.refresh();
    } catch (cause) {
      if (cause instanceof ApiError && (cause.status === 410 || cause.status === 409)) {
        setError(`${message(cause)} Upload the file again.`);
        setSelected(null);
      } else if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else setError(message(cause));
    } finally {
      setPending(false);
    }
  }

  return <section className="directory" aria-labelledby="imports-title">
    <header><h2 id="imports-title">Spreadsheet import</h2></header>
    <div className="management-body">
      <form onSubmit={preview}>
        <fieldset className="workforce-fields" disabled={pending}>
          <legend>Upload a lead file</legend>
          {ownBranch === null && <label>Branch<select value={scoped} onChange={(event) => { setBranch(event.target.value); setPage(1); setSelected(null); }}>
            {options.data?.branches.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
          </select></label>}
          <label>File<input ref={input} type="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" /></label>
          <p>Required columns: title, name, phone, country. Optional: owner_email, stage, source, campaign, reference, and custom field labels.</p>
          <div className="form-actions"><button className="primary" disabled={pending}>Preview file</button></div>
        </fieldset>
      </form>
      <Feedback error={error || options.error || batches.error} notice={notice} />
      {selected && <ImportPreview batch={selected} pending={pending} commit={commit} onSessionExpired={onSessionExpired} />}
      <h3>Recent batches</h3>
      {batches.data && (batches.data.data.length ? <ul className="structure-list">
        {batches.data.data.map((batch) => <li key={batch.id}>
          <div><strong>{batch.filename}</strong> · {batch.branch} · {batch.status}
            <small>{batch.totals.accepted} accepted · {batch.totals.rejected} rejected · {batch.totals.duplicate} duplicate · {batch.totals.review} review</small></div>
          <button type="button" onClick={() => setSelected(batch)}>Open</button>
        </li>)}
      </ul> : <p>No import batches yet.</p>)}
      {batches.data && <PageControls meta={batches.data.meta} change={setPage} label="Import pages" />}
    </div>
  </section>;
}

function plural(count: number, one: string, many: string): string {
  return count === 1 ? one : many;
}

function ImportPreview({ batch, pending, commit, onSessionExpired }: {
  batch: CrmImportBatch; pending: boolean; commit: () => void; onSessionExpired: () => void;
}) {
  const [page, setPage] = useState(1);
  const load = useCallback(() => api.importRows(batch.id, page), [batch.id, page]);
  const rows = usePanel(load, onSessionExpired);
  const counts = batch.totals;
  return <section className="import-preview" aria-label="Import preview">
    <h3>{batch.filename} · {batch.branch}</h3>
    <dl>
      <div><dt>Rows</dt><dd>{counts.total}</dd></div>
      <div><dt>Accepted</dt><dd>{counts.accepted}</dd></div>
      <div><dt>Duplicate</dt><dd>{counts.duplicate}</dd></div>
      <div><dt>Review</dt><dd>{counts.review}</dd></div>
      <div><dt>Rejected</dt><dd>{counts.rejected}</dd></div>
    </dl>
    <Feedback error={rows.error} notice="" />
    {batch.result && <p role="status">Committed: {batch.result.leads} {plural(batch.result.leads, "enquiry", "enquiries")} and {batch.result.contacts} {plural(batch.result.contacts, "contact", "contacts")} created. {batch.result.skipped} {plural(batch.result.skipped, "row", "rows")} skipped.</p>}
    {batch.status === "preview" && <div className="section-actions">
      <button className="primary" type="button" disabled={pending || counts.accepted === 0} onClick={commit}>Commit accepted rows</button>
      <a href={api.importErrorsUrl(batch.id)} download>Download rejected rows</a>
    </div>}
    {rows.data && <table>
      <caption>Row results</caption>
      <thead><tr><th scope="col">Row</th><th scope="col">Status</th><th scope="col">Message</th><th scope="col">Lead</th></tr></thead>
      <tbody>{rows.data.data.map((row: CrmImportRow) => <tr key={row.id}>
        <td>{row.row_number}</td><td>{row.status}</td><td>{row.errors.join(" ")}</td><td>{row.lead_id ?? "—"}</td>
      </tr>)}</tbody>
    </table>}
    {rows.data && <PageControls meta={rows.data.meta} change={setPage} label="Import row pages" />}
  </section>;
}
