"use client";

import { useCallback, useState, type FormEvent } from "react";
import { api } from "../lib/api";
import { Feedback, usePanel } from "./management-panel";

const statusLabels: Record<string, string> = { pass: "Pass", fail: "Fail", missing: "Missing", ready: "Ready", blocked: "Blocked" };
const scopes = [
  { value: "routing", label: "Branch routing and callback ownership" },
  { value: "privacy", label: "Privacy fulfilment" },
] as const;

export default function Readiness({ onSessionExpired }: { onSessionExpired: () => void }) {
  const panel = usePanel(useCallback(() => api.readinessReport(), []), onSessionExpired);
  const [running, setRunning] = useState(false);
  const [error, setError] = useState("");
  const report = panel.data;
  const run = report?.latest_run ?? null;

  async function start() {
    setRunning(true);
    setError("");
    try {
      await api.runReadiness();
      panel.refresh();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "The live checks could not run.");
    } finally {
      setRunning(false);
    }
  }

  return <section className="directory" aria-labelledby="readiness-title">
    <header className="section-actions">
      <h2 id="readiness-title">Staging readiness</h2>
      <button type="button" disabled={running} onClick={() => void start()}>{running ? "Running live checks…" : "Run live checks"}</button>
    </header>
    <div className="management-body">
      <Feedback error={error || panel.error} notice={panel.notice} />
      {report && <>
        <p>{report.environment === report.expected_environment
          ? `This stack runs as ${report.environment}.`
          : `This stack runs as ${report.environment}; staging is expected.`}</p>

        <div className="table-scroll" role="region" tabIndex={0} aria-label="Last live run">
        <table>
          <caption>Last live run</caption>
          <thead><tr><th scope="col">Check</th><th scope="col">Status</th><th scope="col">Detail</th><th scope="col">Time (ms)</th><th scope="col">Checked</th></tr></thead>
          <tbody>{run?.checks.map((check) => <tr key={check.key}>
            <th scope="row">{check.label}</th>
            <td><span className={"readiness-status " + check.status}>{statusLabels[check.status] ?? check.status}</span></td>
            <td>{check.detail}</td>
            <td>{check.latency_ms ?? "—"}</td>
            <td><time dateTime={check.checked_at}>{new Date(check.checked_at).toLocaleString()}</time></td>
          </tr>) ?? <tr><td colSpan={5}>No live run is recorded for this organization. Run the checks to collect evidence.</td></tr>}</tbody>
        </table>
        </div>
        {run && <p>{statusLabels[run.status] ?? run.status} · finished {run.finished_at ? new Date(run.finished_at).toLocaleString() : "in progress"}</p>}

        <div className="table-scroll" role="region" tabIndex={0} aria-label="Required secret-store references">
        <table>
          <caption>Required secret-store references</caption>
          <thead><tr><th scope="col">Reference</th><th scope="col">Names</th><th scope="col">State</th><th scope="col">Use</th><th scope="col">Guide</th></tr></thead>
          <tbody>{report.references.map((reference) => <tr key={reference.key}>
            <th scope="row">{reference.label}</th>
            <td><code>{reference.env.join(", ")}</code></td>
            <td><span className={"readiness-status " + reference.state}>{statusLabels[reference.state] ?? reference.state}</span></td>
            <td>{reference.purpose}</td>
            <td><a href={reference.docs} target="_blank" rel="noreferrer">Provider guide</a></td>
          </tr>)}</tbody>
        </table>
        </div>

        <ApprovalForm onSessionExpired={onSessionExpired} refresh={panel.refresh} />
        <div className="table-scroll" role="region" tabIndex={0} aria-label="Recorded sign-offs">
        <table>
          <caption>Recorded sign-offs</caption>
          <thead><tr><th scope="col">Scope</th><th scope="col">Decision</th><th scope="col">Reference</th><th scope="col">Approver</th><th scope="col">Decided</th></tr></thead>
          <tbody>{report.approvals.length ? report.approvals.map((approval) => <tr key={approval.id}>
            <td>{scopes.find((item) => item.value === approval.scope)?.label ?? approval.scope}</td>
            <td><span className={"readiness-status " + approval.decision}>{approval.decision}</span></td>
            <td>{approval.reference}{approval.note ? ` · ${approval.note}` : ""}</td>
            <td>{approval.approver_employee_id} ({approval.approver_role})</td>
            <td><time dateTime={approval.decided_at}>{new Date(approval.decided_at).toLocaleString()}</time></td>
          </tr>) : <tr><td colSpan={5}>No sign-off is recorded. Both scopes stay blocked until a Super Admin records a decision.</td></tr>}</tbody>
        </table>
        </div>
      </>}
    </div>
  </section>;
}

function ApprovalForm({ onSessionExpired, refresh }: { onSessionExpired: () => void; refresh: () => void }) {
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const values = new FormData(form);
    setPending(true);
    setError("");
    setNotice("");
    try {
      await api.recordApproval({
        scope: String(values.get("scope")) as "routing" | "privacy",
        decision: String(values.get("decision")) as "approved" | "rejected" | "withdrawn",
        reference: String(values.get("reference") ?? "").trim(),
        note: String(values.get("note") ?? "").trim() || undefined,
      });
      form.reset();
      setNotice("The decision is recorded. Run the live checks to confirm the sign-off row.");
      refresh();
    } catch (cause) {
      if (cause instanceof Error && "status" in cause && cause.status === 401) onSessionExpired();
      else setError(cause instanceof Error ? cause.message : "The decision could not be recorded.");
    } finally {
      setPending(false);
    }
  }

  return <form onSubmit={submit}>
    <fieldset className="workforce-fields" disabled={pending}>
      <legend>Record a Super Admin decision</legend>
      <label>Scope<select name="scope">{scopes.map((scope) => <option key={scope.value} value={scope.value}>{scope.label}</option>)}</select></label>
      <label>Decision<select name="decision">
        <option value="approved">Approved</option><option value="rejected">Rejected</option><option value="withdrawn">Withdrawn</option>
      </select></label>
      <label>Reference<input name="reference" required maxLength={200} placeholder="Ticket or document reference" /></label>
      <label>Note<textarea name="note" maxLength={500} /></label>
      {error && <p className="form-feedback error" role="alert">{error}</p>}
      {notice && <p className="form-feedback" role="status">{notice}</p>}
      <div className="form-actions"><button className="primary">Record decision</button></div>
    </fieldset>
  </form>;
}
