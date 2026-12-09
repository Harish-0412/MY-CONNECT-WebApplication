"use client";

import { useCallback, useState, type FormEvent } from "react";
import { api, type CrmCatalogItem, type CrmCatalogKind, type CrmCatalogOptions } from "../lib/api";
import { Feedback, usePanel } from "./management-panel";

const labels: Record<CrmCatalogKind, string> = {
  stage: "Lead stage", disposition: "Disposition", field: "Custom field", campaign: "Campaign", source: "Lead source",
};
const kinds = Object.keys(labels) as CrmCatalogKind[];
const localKinds: readonly CrmCatalogKind[] = ["field", "campaign", "source"];
const fieldTypes = ["text", "integer", "number", "boolean", "date", "choice"] as const;

export default function CatalogSettings({ ownBranch, onSessionExpired }: { ownBranch: string | null; onSessionExpired: () => void }) {
  const [branch, setBranch] = useState(ownBranch ?? "");
  const branches = usePanel(api.workforceOptions, onSessionExpired);
  return <section className="directory" aria-labelledby="catalog-title">
    <header><h2 id="catalog-title">CRM settings</h2></header>
    <div className="management-body">
      {ownBranch === null && <label>Configuration scope
        <select value={branch} onChange={(event) => setBranch(event.target.value)}>
          <option value="">Organization defaults</option>
          {branches.data?.branches.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
        </select>
      </label>}
      <Feedback error={branches.error} notice="" />
      <CatalogScope key={branch} branch={branch} ownBranch={ownBranch} onSessionExpired={onSessionExpired} />
    </div>
  </section>;
}

function CatalogScope({ branch, ownBranch, onSessionExpired }: {
  branch: string; ownBranch: string | null; onSessionExpired: () => void;
}) {
  const [kind, setKind] = useState<CrmCatalogKind>(branch ? "field" : "stage");
  const [editing, setEditing] = useState<CrmCatalogItem | "new" | null>(null);
  const load = useCallback(() => api.crmCatalogSettings(branch), [branch]);
  const panel = usePanel(load, onSessionExpired);
  const items = panel.data ?? [];
  const canCreate = !branch || localKinds.includes(kind);

  function save(label: string, archived: boolean, options: CrmCatalogOptions): Promise<unknown> | undefined {
    if (!editing) return;
    return panel.run<unknown>(() => editing === "new"
      ? api.createCatalogItem({ kind, label, options, branch_id: branch || null })
      : api.updateCatalogItem(editing.id, { revision: editing.revision, label, archived, options }),
    "Catalog entry saved.", () => setEditing(null));
  }

  return <>
    <div className="section-actions">
      <label>Catalog<select value={kind} onChange={(event) => {
        setKind(event.target.value as CrmCatalogKind); setEditing(null); panel.clear();
      }}>{kinds.map((item) => <option key={item} value={item}>{labels[item]}</option>)}</select></label>
      {canCreate && <button type="button" disabled={!panel.data || panel.busy} onClick={() => setEditing("new")}>Add entry</button>}
    </div>
    <Feedback error={panel.error} notice={panel.notice} />
    {editing && <CatalogEditor key={editing === "new" ? kind : editing.id} kind={kind}
      entry={editing === "new" ? undefined : editing} stages={items.filter((item) => item.kind === "stage")}
      busy={panel.busy} save={save} close={() => setEditing(null)} />}
    {panel.data && <ul className="structure-list">{items.filter((item) => item.kind === kind).map((item) => {
      const editable = ownBranch === null || item.branch_id === ownBranch;
      return <li key={item.id}>
        <div><strong>{item.label}</strong> · {item.branch_id ? "Branch" : "Organization"}{item.archived && " · Archived"}
          <small>{item.id}</small></div>
        {editable && <button type="button" aria-label={"Edit " + item.label} disabled={panel.busy} onClick={() => setEditing(item)}>Edit</button>}
      </li>;
    })}</ul>}
    {panel.data && !items.some((item) => item.kind === kind) && <p>No entries in this catalog.</p>}
  </>;
}

function CatalogEditor({ kind, entry, stages, busy, save, close }: {
  kind: CrmCatalogKind; entry?: CrmCatalogItem; stages: CrmCatalogItem[]; busy: boolean;
  save: (label: string, archived: boolean, options: CrmCatalogOptions) => Promise<unknown> | undefined; close: () => void;
}) {
  const [fieldType, setFieldType] = useState(entry?.options.type ?? "text");
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const label = String(form.get("label")).trim();
    const options: CrmCatalogOptions = {};
    if (kind === "stage") {
      options.initial = form.has("initial");
      options.next = form.getAll("next").map(String);
    } else if (kind === "disposition") {
      options.note_required = form.has("note_required");
    } else if (kind === "field") {
      options.type = fieldType;
      options.required = form.has("required_field");
      if (fieldType === "choice") options.choices = String(form.get("choices")).split(/\r?\n/).map((item) => item.trim()).filter(Boolean);
    }
    void save(label, form.has("archived"), options);
  }

  return <form onSubmit={submit}><fieldset className="workforce-fields" disabled={busy}>
    <legend>{entry ? "Edit" : "Add"} {labels[kind].toLowerCase()}</legend>
    <label>Label<input name="label" maxLength={120} required defaultValue={entry?.label} /></label>
    {kind === "stage" && <>
      <label><span><input name="initial" type="checkbox" defaultChecked={entry?.options.initial} /> Allow on new leads</span></label>
      <fieldset><legend>Allowed next stages</legend>{stages.filter((stage) => stage.id !== entry?.id).map((stage) =>
        <label key={stage.id} style={{ display: "block" }}><input type="checkbox" name="next" value={stage.id}
          defaultChecked={entry?.options.next?.includes(stage.id)} /> {stage.label}{stage.archived && " (archived)"}</label>)}</fieldset>
    </>}
    {kind === "disposition" && <label><span><input name="note_required" type="checkbox" defaultChecked={entry?.options.note_required} /> Require a note</span></label>}
    {kind === "field" && <>
      <label>Field type<select value={fieldType} onChange={(event) => setFieldType(event.target.value as typeof fieldType)}>
        {fieldTypes.map((type) => <option key={type} value={type}>{type}</option>)}</select></label>
      <label><span><input name="required_field" type="checkbox" defaultChecked={entry?.options.required} /> Required on intake</span></label>
      {fieldType === "choice" && <label>Choices, one per line<textarea name="choices" required defaultValue={entry?.options.choices?.join("\n")} /></label>}
    </>}
    {entry && <label><span><input type="checkbox" name="archived" defaultChecked={entry.archived} /> Archived</span></label>}
    <div className="form-actions"><button className="primary">Save entry</button><button type="button" onClick={close}>Cancel</button></div>
  </fieldset></form>;
}
