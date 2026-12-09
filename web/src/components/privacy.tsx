"use client";

import { useCallback, useState, type FormEvent } from "react";
import { api, type ContactPreferences, type PrivacyKind } from "../lib/api";
import { Feedback, PageControls, usePanel } from "./management-panel";

const kinds: { value: PrivacyKind; label: string }[] = [
  { value: "opt_out", label: "Opt out of contact" },
  { value: "withdrawal", label: "Withdraw consent" },
  { value: "erasure", label: "Erase personal data" },
  { value: "correction", label: "Correct personal data" },
  { value: "access", label: "Provide a copy of data" },
];
const channels = ["call", "sms", "email", "whatsapp"] as const;
const nextSteps: Record<string, { status: string; label: string }[]> = {
  received: [{ status: "verifying", label: "Start verification" }, { status: "rejected", label: "Reject" }],
  verifying: [{ status: "approved", label: "Approve" }, { status: "rejected", label: "Reject" }],
  approved: [{ status: "rejected", label: "Reject" }],
};

export default function Privacy({ ownBranch, onSessionExpired }: { ownBranch: string | null; onSessionExpired: () => void }) {
  const options = usePanel(api.workforceOptions, onSessionExpired);
  const [branch, setBranch] = useState(ownBranch ?? "");
  const [status, setStatus] = useState("");
  const [kind, setKind] = useState("");
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);
  const scoped = branch || ownBranch || options.data?.branches[0]?.id || "";
  const load = useCallback(() => api.privacyRequests(page, status, kind), [page, status, kind]);
  const cases = usePanel(load, onSessionExpired);

  return <section className="directory" aria-labelledby="privacy-title">
    <header className="section-actions"><h2 id="privacy-title">Privacy requests</h2>
      <button type="button" onClick={() => setCreating(!creating)}>{creating ? "Close form" : "Record request"}</button></header>
    <div className="management-body">
      <Feedback error={cases.error || options.error} notice={cases.notice} />
      {creating && <RequestForm branch={scoped} ownBranch={ownBranch} options={options.data?.branches ?? []}
        onBranch={setBranch} onSessionExpired={onSessionExpired}
        done={(id) => { setCreating(false); setSelected(id); cases.refresh(); }} />}
      <div className="section-actions">
        {ownBranch === null && <label>Branch<select value={scoped} onChange={(event) => { setBranch(event.target.value); setPage(1); }}>
          {options.data?.branches.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
        </select></label>}
        <label>Status<select value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}>
          <option value="">All</option>{["received", "verifying", "approved", "rejected", "fulfilled"].map((item) =>
            <option key={item} value={item}>{item}</option>)}</select></label>
        <label>Kind<select value={kind} onChange={(event) => { setKind(event.target.value); setPage(1); }}>
          <option value="">All</option>{kinds.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</select></label>
      </div>
      {cases.data && (cases.data.data.length ? <table>
        <caption>Privacy request queue</caption>
        <thead><tr><th scope="col">Reference</th><th scope="col">Kind</th><th scope="col">Status</th><th scope="col">Person</th><th scope="col">Due</th><th scope="col">Action</th></tr></thead>
        <tbody>{cases.data.data.map((row) => <tr key={row.id}>
          <td>{row.reference}</td><td>{label(row.kind)}</td><td>{row.status}</td>
          <td>{row.subject_name ?? "Unlinked"}</td>
          <td><time dateTime={row.sla_due_at}>{new Date(row.sla_due_at).toLocaleDateString()}</time></td>
          <td><button type="button" onClick={() => setSelected(row.id)}>Open</button></td>
        </tr>)}</tbody>
      </table> : <p>No privacy requests in this scope.</p>)}
      {cases.data && <PageControls meta={cases.data.meta} change={setPage} label="Privacy request pages" />}
      {selected && <RequestDetail key={selected} id={selected} refresh={cases.refresh}
        close={() => setSelected(null)} onSessionExpired={onSessionExpired} />}
    </div>
  </section>;
}

function RequestForm({ branch, ownBranch, options, onBranch, onSessionExpired, done }: {
  branch: string; ownBranch: string | null; options: { id: string; name: string }[];
  onBranch: (branch: string) => void; onSessionExpired: () => void; done: (id: string) => void;
}) {
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const text = (key: string) => String(form.get(key) ?? "").trim();
    setPending(true);
    setError("");
    try {
      const created = await api.createPrivacyRequest({
        branch_id: branch, kind: text("kind") as PrivacyKind, channel: text("channel") as typeof channels[number],
        subject_name: text("subject_name"), phone: text("phone"), country: text("country").toUpperCase(),
        details: text("details") || undefined,
      });
      done(created.id);
    } catch (cause) {
      if (cause instanceof Error && "status" in cause && cause.status === 401) onSessionExpired();
      else setError(cause instanceof Error ? cause.message : "The request could not be recorded.");
    } finally {
      setPending(false);
    }
  }
  return <form onSubmit={submit}>
    <fieldset className="workforce-fields" disabled={pending}>
      <legend>Record a privacy request</legend>
      {ownBranch === null && <label>Branch<select value={branch} onChange={(event) => onBranch(event.target.value)}>
        {options.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}</select></label>}
      <label>Request type<select name="kind">{kinds.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}</select></label>
      <label>Received by<select name="channel">{channels.map((item) => <option key={item} value={item}>{item}</option>)}</select></label>
      <label>Person name<input name="subject_name" required maxLength={150} /></label>
      <label>Phone country (two-letter code)<input name="country" required placeholder="IN" pattern="[a-zA-Z]{2}" maxLength={2} /></label>
      <label>Phone number<input name="phone" type="tel" required maxLength={40} /></label>
      <label>Details<textarea name="details" maxLength={2000} /></label>
      {error && <p className="form-feedback error" role="alert">{error}</p>}
      <div className="form-actions"><button className="primary">Record request</button></div>
    </fieldset>
  </form>;
}

function RequestDetail({ id, refresh, close, onSessionExpired }: {
  id: string; refresh: () => void; close: () => void; onSessionExpired: () => void;
}) {
  const load = useCallback(() => api.privacyRequest(id), [id]);
  const panel = usePanel(load, onSessionExpired);
  const detail = panel.data;
  const contactId = detail?.contact_id ?? null;
  const [reason, setReason] = useState("");
  const preferences = usePanel(useCallback(async () => contactId
    ? await api.contactPreferences(contactId) : null, [contactId]), onSessionExpired);

  async function transition(status: string) {
    if (!detail) return;
    await panel.run<unknown>(() => api.transitionPrivacy(detail.id, {
      revision: detail.revision, status: status as "verifying" | "approved" | "rejected",
      reason: reason || undefined,
    }), "Request updated.", () => { setReason(""); refresh(); });
  }
  async function fulfil(hold: boolean) {
    if (!detail) return;
    await panel.run<unknown>(() => api.fulfilPrivacy(detail.id, {
      revision: detail.revision, reason: reason || undefined, retention_hold: hold,
    }), "Request fulfilled.", () => { setReason(""); refresh(); });
  }

  return <section aria-label="Privacy request detail">
    <div className="section-actions"><h3>{detail?.reference ?? "Request"}</h3><button type="button" onClick={close}>Close</button></div>
    <Feedback error={panel.error || preferences.error} notice={panel.notice} />
    {detail && <>
      <p>{label(detail.kind)} · {detail.branch} · received {new Date(detail.created_at).toLocaleString()} · due {new Date(detail.sla_due_at).toLocaleDateString()}</p>
      <p>Status: <strong>{detail.status}</strong>{detail.suppressed && " · Number suppressed"}{detail.status === "fulfilled" && " · Fulfilled " + new Date(detail.fulfilled_at ?? detail.updated_at).toLocaleString()}</p>
      {detail.subject_name && <p>Person: {detail.subject_name}</p>}
      {detail.details && <p>{detail.details}</p>}
      {detail.decision_reason && <p>Decision: {detail.decision_reason}</p>}
      <label>Decision note<textarea value={reason} onChange={(event) => setReason(event.target.value)} maxLength={500} /></label>
      <div className="form-actions">
        {(nextSteps[detail.status] ?? []).map((step) => <button key={step.status} type="button" disabled={panel.busy}
          onClick={() => void transition(step.status)}>{step.label}</button>)}
        {detail.status === "approved" && <button className="primary" type="button" disabled={panel.busy}
          onClick={() => void fulfil(false)}>Fulfil and suppress</button>}
        {detail.status === "approved" && <button type="button" disabled={panel.busy}
          onClick={() => void fulfil(true)}>Keep under a lawful hold</button>}
      </div>
      <h4>History</h4>
      <ol>{detail.events.map((event) => <li key={event.id}><strong>{event.kind}</strong> · {event.actor_name} ·{" "}
        <time dateTime={event.occurred_at}>{new Date(event.occurred_at).toLocaleString()}</time>
        {event.note && <p>{event.note}</p>}</li>)}</ol>
      {preferences.data && <ContactPreferenceTable value={preferences.data} onSessionExpired={onSessionExpired}
        refresh={preferences.refresh} />}
    </>}
  </section>;
}

export function ContactPreferenceTable({ value, onSessionExpired, refresh }: {
  value: ContactPreferences; onSessionExpired: () => void; refresh: () => void;
}) {
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");
  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setPending(true);
    setError("");
    try {
      await api.saveContactPreference(value.contact_id, {
        channel: String(form.get("channel")) as "call" | "sms" | "email" | "whatsapp",
        purpose: String(form.get("purpose")) as "marketing" | "service" | "research",
        state: String(form.get("state")) as "granted" | "withdrawn" | "opted_out",
        source: String(form.get("source") ?? "").trim() || "administrator",
        evidence: String(form.get("evidence") ?? "").trim() || undefined,
      });
      refresh();
    } catch (cause) {
      if (cause instanceof Error && "status" in cause && cause.status === 401) onSessionExpired();
      else setError(cause instanceof Error ? cause.message : "The preference could not be saved.");
    } finally {
      setPending(false);
    }
  }
  return <section aria-label="Contact preferences">
    <h4>Contact preferences{value.suppressed && " · Number suppressed"}</h4>
    {value.items.length > 0 && <ul className="structure-list">{value.items.map((item) => <li key={item.id}>
      <div><strong>{item.channel} · {item.purpose}</strong> · {item.state} · {item.source}</div></li>)}</ul>}
    {error && <p className="form-feedback error" role="alert">{error}</p>}
    <form onSubmit={save}><fieldset className="workforce-fields" disabled={pending}>
      <legend>Record a preference</legend>
      <label>Channel<select name="channel"><option value="call">call</option><option value="sms">sms</option>
        <option value="email">email</option><option value="whatsapp">whatsapp</option></select></label>
      <label>Purpose<select name="purpose"><option value="marketing">marketing</option>
        <option value="service">service</option><option value="research">research</option></select></label>
      <label>State<select name="state"><option value="granted">granted</option><option value="withdrawn">withdrawn</option>
        <option value="opted_out">opted out</option></select></label>
      <label>Source<input name="source" maxLength={40} placeholder="web_form" /></label>
      <label>Evidence<input name="evidence" maxLength={500} /></label>
      <div className="form-actions"><button>Save preference</button></div>
    </fieldset></form>
  </section>;
}

function label(kind: string): string {
  return kinds.find((item) => item.value === kind)?.label ?? kind;
}
