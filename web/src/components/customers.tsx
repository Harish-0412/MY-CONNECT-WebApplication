"use client";

import { useCallback, useState, type FormEvent } from "react";
import { api, type CrmAttribution, type CrmCatalogItem, type CrmContact, type CrmEffectiveCatalog, type CrmLeadProfile, type Role } from "../lib/api";
import { Feedback, PageControls, usePanel } from "./management-panel";
import { ContactPreferenceTable } from "./privacy";

type Props = { role?: Role; manage: boolean; canCall: boolean; onSessionExpired: () => void };
const contactLink = (id: string) => "#customers/contact/" + encodeURIComponent(id);
const leadLink = (id: string) => "#customers/lead/" + encodeURIComponent(id);

export default function Customers({ path, ...props }: Props & { path: string }) {
  const [, view, id] = path.split("/");
  if (view === "contact" && id) return <ContactProfile id={id} {...props} />;
  if (view === "lead" && id) return <LeadProfile id={id} {...props} />;
  if (view === "new" && props.manage) return <Intake onSessionExpired={props.onSessionExpired} />;
  return <Directory {...props} />;
}

function Directory({ role, manage, onSessionExpired }: Props) {
  const [query, setQuery] = useState("");
  const [page, setPage] = useState(1);
  const load = useCallback(() => api.contacts(page, query), [page, query]);
  const panel = usePanel(load, onSessionExpired);
  const heading = role === "employee" ? "My leads"
    : role === "team_leader" ? "Team leads"
      : role === "branch_admin" ? "Branch leads" : "Customer directory";
  const emptyText = role === "employee"
    ? (query ? "No matching assigned leads." : "No leads assigned to you yet. Leads assigned by your team leader or administrator will appear here.")
    : role === "team_leader"
      ? (query ? "No matching leads in your team." : "No leads are assigned to your team yet.")
      : (query ? "No matching contacts in your workspace." : "No contacts or leads in this scope yet.");
  return <section className="directory" aria-labelledby="customers-title">
    <header className="section-actions"><h2 id="customers-title">{heading}</h2>
      {manage && <a href="#customers/new">New customer enquiry</a>}</header>
    <div className="management-body">
      <form className="form-actions" onSubmit={(event) => {
        event.preventDefault(); setPage(1); setQuery(String(new FormData(event.currentTarget).get("q") ?? "").trim());
      }}><label>Customer name<input name="q" type="search" maxLength={150} /></label><button>Search contacts</button></form>
      <Feedback error={panel.error} notice="" />
      {panel.data && <>{panel.data.data.length ? <ul className="structure-list">{panel.data.data.map((contact) => <li key={contact.id}>
        <a href={contactLink(contact.id)}>{contact.name}</a><span>{contact.branch}</span></li>)}</ul> : <p className="empty-state">{emptyText}</p>}
        <PageControls meta={panel.data.meta} change={setPage} label="Contact pages" /></>}
    </div>
  </section>;
}

function ContactProfile({ id, manage, onSessionExpired }: Props & { id: string }) {
  const [page, setPage] = useState(1);
  const [adding, setAdding] = useState(false);
  const load = useCallback(() => api.contact(id, page), [id, page]);
  const panel = usePanel(load, onSessionExpired);
  const preferences = usePanel(useCallback(async () => manage ? await api.contactPreferences(id) : null,
    [id, manage]), onSessionExpired);
  const profile = panel.data;
  if (adding && profile && manage) return <Intake contact={profile} onSessionExpired={onSessionExpired} cancel={() => setAdding(false)} />;
  return <section className="directory management-body" aria-label="Customer profile">
    <a href="#customers">Back to customers</a><Feedback error={panel.error} notice="" />
    {profile && <><h2>{profile.name}</h2><p>{profile.branch}</p><div className="section-actions"><h3>Enquiries</h3>
      {manage && <button onClick={() => setAdding(true)}>Add enquiry</button>}</div>
      <ul className="structure-list">{profile.leads.map((lead) => <li key={lead.id}><a href={leadLink(lead.id)}>{lead.title}</a>
        <time dateTime={lead.created_at}>{new Date(lead.created_at).toLocaleString()}</time></li>)}</ul>
      <PageControls meta={profile.meta} change={setPage} label="Enquiry pages" />
      {preferences.data && <ContactPreferenceTable value={preferences.data}
        onSessionExpired={onSessionExpired} refresh={preferences.refresh} />}</>}
  </section>;
}

function LeadProfile({ id, manage, canCall, onSessionExpired }: Props & { id: string }) {
  const [page, setPage] = useState(1);
  const [requestId, setRequestId] = useState(() => crypto.randomUUID());
  const load = useCallback(() => api.lead(id, page), [id, page]);
  const panel = usePanel(load, onSessionExpired);
  const assignments = usePanel(useCallback(async () => manage ? await api.leadAssignments(id) : [],
    [id, manage]), onSessionExpired);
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
      <div className="section-actions"><p>Assigned to {lead.owner ?? "branch intake"}</p>
        {canCall && <a href={"#telephony/lead/" + encodeURIComponent(lead.id)}>Call this lead</a>}</div>
      <Attribution value={lead.attribution} />
      {manage && <LeadCatalogUpdate key={lead.catalog_revision} lead={lead} onSessionExpired={onSessionExpired}
        refresh={() => { setPage(1); panel.refresh(); }} />}
      {assignments.data && assignments.data.length > 0 && <><h3>Assignment history</h3>
        <ol>{assignments.data.map((entry) => <li key={entry.id}><strong>{entry.employee_name ?? "Branch queue"}</strong>
          {" · "}{entry.rule.replace("_", " ")} · <time dateTime={entry.occurred_at}>{new Date(entry.occurred_at).toLocaleString()}</time>
          {entry.note && <p>{entry.note}</p>}</li>)}</ol></>}
      <h3>Timeline</h3>
      <ol>{lead.timeline.map((entry) => <li key={entry.id}><strong>{entry.kind === "lead.created" ? "Enquiry opened" : entry.kind === "note.added" ? "Note added" : entry.kind === "lead.imported" ? "Imported" : entry.kind === "lead.assigned" ? "Assignment changed" : "Lead updated"}</strong>
        {" · "}{entry.actor_name} · <time dateTime={entry.occurred_at}>{new Date(entry.occurred_at).toLocaleString()}</time>
        <Attribution value={entry.attribution} />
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
  const loadCatalog = useCallback(async () => selectedBranch ? { branch: selectedBranch, catalog: await api.crmCatalog(selectedBranch) } : null, [selectedBranch]);
  const catalog = usePanel(loadCatalog, onSessionExpired);
  const activeCatalog = catalog.data?.branch === selectedBranch ? catalog.data.catalog : null;
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const text = (key: string) => String(form.get(key) ?? "").trim();
    if (!activeCatalog) return;
    const entries = activeCatalog.items.filter((item) => item.kind === "field").flatMap<[string, string | number | boolean]>((field) => {
      const value = text("field-" + field.id);
      if (value === "") return [];
      if (field.options.type === "boolean") return [[field.id, value === "true"]];
      if (field.options.type === "integer" || field.options.type === "number") return [[field.id, Number(value)]];
      return [[field.id, value]];
    });
    await catalog.run(async () => {
      const created = await api.intake({ request_id: requestId, branch_id: selectedBranch, title: text("title"),
        owner_id: text("owner") || null, catalog_version: activeCatalog.version, stage_id: text("stage_id") || undefined,
        source_id: text("source_id") || undefined, campaign_id: text("campaign_id") || undefined,
        custom_fields: Object.fromEntries(entries), ...(contact ? { contact_id: contact.id } : {
          name: text("name"), phone: text("phone"), country: text("country").toUpperCase(),
        }) });
      window.location.hash = leadLink(created.id);
    }, "Enquiry opened.", () => {});
  }
  return <section className="directory management-body" aria-labelledby="intake-title">
    <a href="#customers">Back to customers</a><h2 id="intake-title">{contact ? "New enquiry for " + contact.name : "New customer enquiry"}</h2>
    <Feedback error={options.error || catalog.error} notice="" />
    {options.data && (selectedBranch ? <form onSubmit={submit}><fieldset className="workforce-fields" disabled={catalog.busy}>
      {contact ? <p>{contact.branch}</p> : <>
        <label htmlFor="crm-branch">Branch</label><select id="crm-branch" value={selectedBranch} onChange={(event) => setBranch(event.target.value)}>
          {options.data.branches.map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}</select>
        <label>Contact name<input name="name" required maxLength={150} /></label>
        <label>Phone country (two-letter code)<input name="country" required placeholder="IN" pattern="[a-zA-Z]{2}" maxLength={2} /></label>
        <label>Contact phone<input name="phone" type="tel" required maxLength={40} /></label>
      </>}
      <label>Enquiry title<input name="title" required maxLength={180} /></label>
      <OwnerPicker key={selectedBranch} branch={selectedBranch} onSessionExpired={onSessionExpired} />
      {activeCatalog && <IntakeCatalog key={selectedBranch + activeCatalog.version} catalog={activeCatalog} />}
      <div className="form-actions"><button className="primary" disabled={!activeCatalog}>Open enquiry</button>
        {cancel && <button type="button" onClick={cancel}>Cancel</button>}</div>
    </fieldset></form> : <p>Create a branch before opening an enquiry.</p>)}
  </section>;
}

function Attribution({ value }: { value: CrmAttribution | null }) {
  if (!value) return null;
  const rows = [
    ["Stage at intake", value.initial_stage?.label], ["Stage", value.stage?.label], ["Source", value.source?.label],
    ["Campaign", value.campaign?.label], ["Disposition", value.disposition?.label],
    ...(value.custom_fields ?? []).map((field) => [field.label, typeof field.value === "boolean" ? (field.value ? "Yes" : "No") : field.value]),
  ].filter(([, label]) => label !== undefined);
  return rows.length ? <dl>{rows.map(([key, label], index) => <div key={index}><dt>{key}</dt><dd>{label}</dd></div>)}</dl> : null;
}

function CatalogSelect({ title, name, items, required = false }: {
  title: string; name: string; items: CrmCatalogItem[]; required?: boolean;
}) {
  if (!items.length) return null;
  return <label>{title}<select name={name} required={required} defaultValue={required && items.length === 1 ? items[0].id : ""}>
    <option value="">{required ? "Select an option" : "None"}</option>
    {items.map((item) => <option key={item.id} value={item.id}>{item.label} ({item.branch_id ? "Branch" : "Organization"})</option>)}
  </select></label>;
}

function IntakeCatalog({ catalog }: { catalog: CrmEffectiveCatalog }) {
  const items = catalog.items;
  return <>
    <CatalogSelect title="Initial stage" name="stage_id" required items={items.filter((item) => item.kind === "stage" && item.options.initial)} />
    <CatalogSelect title="Lead source" name="source_id" items={items.filter((item) => item.kind === "source")} />
    <CatalogSelect title="Campaign" name="campaign_id" items={items.filter((item) => item.kind === "campaign")} />
    {items.filter((item) => item.kind === "field").map((item) => <label key={item.id}>{item.label} ({item.branch_id ? "Branch" : "Organization"})<FieldValue field={item} /></label>)}
  </>;
}

function FieldValue({ field }: { field: CrmCatalogItem }) {
  const { type, choices, required } = field.options;
  const name = "field-" + field.id;
  if (type === "choice" || type === "boolean") {
    return <select name={name} required={required}><option value="">Select an option</option>
      {type === "choice" ? choices?.map((choice) => <option key={choice}>{choice}</option>)
        : <><option value="true">Yes</option><option value="false">No</option></>}
    </select>;
  }
  if (type === "integer" || type === "number") {
    return <input name={name} type="number" step={type === "integer" ? 1 : "any"} required={required} />;
  }
  return <input name={name} type={type === "date" ? "date" : "text"} maxLength={2000} required={required} />;
}

function LeadCatalogUpdate({ lead, onSessionExpired, refresh }: {
  lead: CrmLeadProfile; onSessionExpired: () => void; refresh: () => void;
}) {
  const current = lead.attribution?.stage?.id;
  const load = useCallback(() => api.crmCatalog(lead.branch_id, current), [lead.branch_id, current]);
  const catalog = usePanel(load, onSessionExpired);
  const active = catalog.data?.items ?? [];
  const dispositions = active.filter((item) => item.kind === "disposition");
  const stages = active.filter((item) => catalog.data?.stage_targets.includes(item.id));
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const stage = String(form.get("stage_id") ?? "");
    const disposition = String(form.get("disposition_id") ?? "");
    if (!stage && !disposition) return;
    void catalog.run(() => api.changeAttribution(lead.id, { revision: lead.catalog_revision, catalog_version: catalog.data?.version,
      stage_id: stage || undefined, disposition_id: disposition || undefined, note: String(form.get("note") ?? "") }),
    "", refresh);
  }
  return <>
    <Feedback error={catalog.error} notice="" />
    {(stages.length > 0 || dispositions.length > 0) && <form key={catalog.data?.version} onSubmit={submit}>
      <fieldset className="workforce-fields" disabled={catalog.busy}>
        <legend>Update lead</legend>
        <CatalogSelect title="Move to stage" name="stage_id" items={stages} />
        <CatalogSelect title="Record disposition" name="disposition_id" items={dispositions} />
        {dispositions.length > 0 && <label>Update note<textarea name="note" maxLength={2000} /></label>}
        <button>Save lead update</button>
      </fieldset>
    </form>}
  </>;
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
