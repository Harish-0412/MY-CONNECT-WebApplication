"use client";

import { useCallback, useState, type FormEvent } from "react";
import { api, type CrmContact } from "../lib/api";
import { Feedback, PageControls, usePanel } from "./management-panel";

type Props = { manage: boolean; onSessionExpired: () => void };
const contactLink = (id: string) => "#customers/contact/" + encodeURIComponent(id);
const leadLink = (id: string) => "#customers/lead/" + encodeURIComponent(id);

export default function Customers({ path, ...props }: Props & { path: string }) {
  const [, view, id] = path.split("/");
  if (view === "contact" && id) return <ContactProfile id={id} {...props} />;
  if (view === "lead" && id) return <LeadProfile id={id} {...props} />;
  if (view === "new" && props.manage) return <Intake onSessionExpired={props.onSessionExpired} />;
  return <Directory {...props} />;
}

function Directory({ manage, onSessionExpired }: Props) {
  const [query, setQuery] = useState("");
  const [page, setPage] = useState(1);
  const load = useCallback(() => api.contacts(page, query), [page, query]);
  const panel = usePanel(load, onSessionExpired);
  return <section className="directory" aria-labelledby="customers-title">
    <header className="section-actions"><h2 id="customers-title">Customer directory</h2>
      {manage && <a href="#customers/new">New customer enquiry</a>}</header>
    <div className="management-body">
      <form className="form-actions" onSubmit={(event) => {
        event.preventDefault(); setPage(1); setQuery(String(new FormData(event.currentTarget).get("q") ?? "").trim());
      }}><label>Customer name<input name="q" type="search" maxLength={150} /></label><button>Search contacts</button></form>
      <Feedback error={panel.error} notice="" />
      {panel.data && <>{panel.data.data.length ? <ul className="structure-list">{panel.data.data.map((contact) => <li key={contact.id}>
        <a href={contactLink(contact.id)}>{contact.name}</a><span>{contact.branch}</span></li>)}</ul> : <p>No matching contacts in your workspace.</p>}
        <PageControls meta={panel.data.meta} change={setPage} label="Contact pages" /></>}
    </div>
  </section>;
}

function ContactProfile({ id, manage, onSessionExpired }: Props & { id: string }) {
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const load = useCallback(() => api.contact(id, page), [id, page]);
  const panel = usePanel(load, onSessionExpired);
  const profile = panel.data;
  if (adding && profile && manage) return <Intake contact={profile} onSessionExpired={onSessionExpired} cancel={() => setAdding(false)} />;
  return <section className="directory management-body" aria-label="Customer profile">
    <a href="#customers">Back to customers</a><Feedback error={panel.error} notice="" />
    {profile && <><h2>{profile.name}</h2><p>{profile.branch}</p><div className="section-actions"><h3>Enquiries</h3>
      {manage && <button onClick={() => setAdding(true)}>Add enquiry</button>}</div>
      <ul className="structure-list">{profile.leads.map((lead) => <li key={lead.id}><a href={leadLink(lead.id)}>{lead.title}</a>
        <time dateTime={lead.created_at}>{new Date(lead.created_at).toLocaleString()}</time></li>)}</ul>
      <PageControls meta={profile.meta} change={setPage} label="Enquiry pages" /></>}
  </section>;
}

function LeadProfile({ id, manage, onSessionExpired }: Props & { id: string }) {
  const [page, setPage] = useState(1);
  const [requestId, setRequestId] = useState(() => crypto.randomUUID());
  const load = useCallback(() => api.lead(id, page), [id, page]);
  const panel = usePanel(load, onSessionExpired);
  const lead = panel.data;
  function addNote(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const note = String(new FormData(form).get("note") ?? "").trim();
    if (!note) return;
    void panel.run(() => api.addLeadNote(id, { note, request_id: requestId }), "Note saved.", () => {
      form.reset(); setPage(1); setRequestId(crypto.randomUUID());
    });
  }
  return <section className="directory management-body" aria-label="Lead profile">
    <a href="#customers">Back to customers</a><Feedback error={panel.error} notice={panel.notice} />
    {lead && <><h2>{lead.title}</h2><p><a href={contactLink(lead.contact_id)}>{lead.contact_name}</a> · {lead.branch}</p>
      <p>Assigned to {lead.owner ?? "branch intake"}</p><h3>Timeline</h3>
      <ol>{lead.timeline.map((entry) => <li key={entry.id}><strong>{entry.kind === "lead.created" ? "Enquiry opened" : "Note added"}</strong>
        {" · "}{entry.actor_name} · <time dateTime={entry.occurred_at}>{new Date(entry.occurred_at).toLocaleString()}</time>
        {entry.note && <p>{entry.note}</p>}</li>)}</ol>
      <PageControls meta={lead.meta} change={setPage} label="Timeline pages" />
      {manage && <form onSubmit={addNote}><label>Timeline note<textarea name="note" maxLength={2000} required /></label>
        <button disabled={panel.busy}>Save note</button></form>}</>}
  </section>;
}

function Intake({ contact, onSessionExpired, cancel }: { contact?: CrmContact; onSessionExpired: () => void; cancel?: () => void }) {
  const options = usePanel(api.workforceOptions, onSessionExpired);
  const [branch, setBranch] = useState(contact?.branch_id ?? "");
  const [requestId] = useState(() => crypto.randomUUID());
  const selectedBranch = branch || options.data?.branches[0]?.id || "";
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const text = (key: string) => String(form.get(key) ?? "").trim();
    await options.run(async () => {
      const created = await api.intake({ request_id: requestId, branch_id: selectedBranch, title: text("title"),
        owner_id: text("owner") || null, ...(contact ? { contact_id: contact.id } : {
          name: text("name"), phone: text("phone"), country: text("country").toUpperCase(),
        }) });
      window.location.hash = leadLink(created.id);
    }, "Enquiry opened.", () => {});
  }
  return <section className="directory management-body" aria-labelledby="intake-title">
    <a href="#customers">Back to customers</a><h2 id="intake-title">{contact ? "New enquiry for " + contact.name : "New customer enquiry"}</h2>
    <Feedback error={options.error} notice="" />
    {options.data && (selectedBranch ? <form onSubmit={submit}><fieldset className="workforce-fields" disabled={options.busy}>
      {contact ? <p>{contact.branch}</p> : <>
        <label htmlFor="crm-branch">Branch</label><select id="crm-branch" value={selectedBranch} onChange={(event) => setBranch(event.target.value)}>
          {options.data.branches.map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}</select>
        <label>Contact name<input name="name" required maxLength={150} /></label>
        <label>Phone country (two-letter code)<input name="country" required placeholder="IN" pattern="[a-zA-Z]{2}" maxLength={2} /></label>
        <label>Contact phone<input name="phone" type="tel" required maxLength={40} /></label>
      </>}
      <label>Enquiry title<input name="title" required maxLength={180} /></label>
      <OwnerPicker key={selectedBranch} branch={selectedBranch} onSessionExpired={onSessionExpired} />
      <div className="form-actions"><button className="primary">Open enquiry</button>
        {cancel && <button type="button" onClick={cancel}>Cancel</button>}</div>
    </fieldset></form> : <p>Create a branch before opening an enquiry.</p>)}
  </section>;
}

function OwnerPicker({ branch, onSessionExpired }: { branch: string; onSessionExpired: () => void }) {
  const [query, setQuery] = useState("");
  const [owner, setOwner] = useState<{ id: string; name: string } | null>(null);
  const [page, setPage] = useState(1);
  const load = useCallback(() => api.owners(branch, page, query), [branch, page, query]);
  const panel = usePanel(load, onSessionExpired);
  const rows = panel.data?.data ?? [];
  return <div>
    <label>Find employee<input type="search" value={query} maxLength={150} onChange={(event) => { setQuery(event.target.value); setPage(1); }} /></label>
    <label htmlFor="crm-owner">Initial owner</label>
    <select name="owner" id="crm-owner" value={owner?.id ?? ""} onChange={(event) => setOwner(rows.find((row) => row.id === event.target.value) ?? null)}>
      <option value="">Unassigned branch intake</option>
      {owner && !rows.some((row) => row.id === owner.id) && <option value={owner.id}>{owner.name}</option>}
      {rows.map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}
    </select>
    <Feedback error={panel.error} notice="" />
    {panel.data && <PageControls meta={panel.data.meta} change={setPage} label="Owner pages" />}
  </div>;
}
