"use client";

import { useState, type FormEvent } from "react";
import { api, type EmployeeSession, type Structure, type StructureItem, type StructureKind } from "../lib/api";
import { Feedback, usePanel } from "./management-panel";

const singular = { organization: "organization", branches: "branch", departments: "department", teams: "team" };
type Editor = { kind: StructureKind | "organization"; item?: StructureItem; remove?: boolean };

export default function Organization({ permissions, onSessionExpired, onChanged }: {
  permissions: EmployeeSession["permissions"]; onSessionExpired: () => void; onChanged: () => void;
}) {
  const panel = usePanel(api.structure, onSessionExpired);
  const [editor, setEditor] = useState<Editor | null>(null);
  const structure = panel.data;
  function open(next: Editor) { panel.clear(); setEditor(next); }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!editor) return;
    const form = new FormData(event.currentTarget);
    const reason = String(form.get("reason")).trim();
    const name = String(form.get("name") ?? "").trim();
    const { kind, item, remove } = editor;
    const fields = { name, reason, ...(kind === "teams" ? { department_id: String(form.get("department") || "") || null } : {}) };
    await panel.run(async () => {
      if (kind === "organization" && item) {
        await api.updateOrganization({ name, reason, timezone: String(form.get("timezone")), revision: item.revision });
      } else if (kind !== "organization") {
        if (item && remove) await api.deleteItem(kind, item.id, { reason, revision: item.revision });
        else if (item) await api.updateItem(kind, item.id, { ...fields, revision: item.revision });
        else await api.createItem(kind, { ...fields, ...(kind === "branches" ? {} : { branch_id: String(form.get("branch")) }) });
      }
      onChanged();
    }, remove ? "Item removed." : "Organization structure saved.", () => setEditor(null));
  }

  return <section className="directory" id="organization" aria-labelledby="structure-title">
    <header><h2 id="structure-title">Organization structure</h2></header>
    <Feedback error={panel.error} notice={panel.notice} />
    {structure && <div className="management-body">
      <div className="section-actions"><div><h3>{structure.organization.name}</h3><p>Business time zone · {structure.organization.timezone}</p></div>
        {permissions.includes("organization.manage") && <button onClick={() => open({ kind: "organization", item: structure.organization })}>Edit organization</button>}
      </div>
      {editor && <StructureForm key={[editor.kind, editor.item?.id, editor.item?.revision, editor.remove].join("-")}
        editor={editor} structure={structure} submit={submit} busy={panel.busy} close={() => setEditor(null)} />}
      {(["branches", "departments", "teams"] as const).map((kind) => {
        const manage = permissions.includes(kind === "branches" ? "branches.manage" : "teams.manage");
        return <section key={kind} aria-label={kind}>
          <div className="section-actions"><h3>{kind[0].toUpperCase() + kind.slice(1)}</h3>
            {manage && <button disabled={panel.busy || (kind !== "branches" && !structure.branches.length)} onClick={() => open({ kind })}>Add {singular[kind]}</button>}</div>
          <ul className="structure-list">{structure[kind].map((row) => <li key={row.id}>
            <div><strong>{row.name}</strong> <small>{[structure.branches.find((branch) => branch.id === row.branch_id)?.name,
              structure.departments.find((department) => department.id === row.department_id)?.name].filter(Boolean).join(" · ")}</small></div>
            {manage && <div className="form-actions"><button disabled={panel.busy} aria-label={"Edit " + row.name} onClick={() => open({ kind, item: row })}>Edit</button>
              <button disabled={panel.busy} aria-label={"Remove " + row.name} onClick={() => open({ kind, item: row, remove: true })}>Remove</button></div>}
          </li>)}</ul>
          {!structure[kind].length && <p>No {kind} in this scope.</p>}
        </section>;
      })}
    </div>}
  </section>;
}

function StructureForm({ editor, structure, submit, busy, close }: {
  editor: Editor; structure: Structure; submit: (event: FormEvent<HTMLFormElement>) => Promise<void>; busy: boolean; close: () => void;
}) {
  const { item, kind, remove } = editor;
  const [branch, setBranch] = useState(item?.branch_id ?? structure.branches[0]?.id ?? "");
  return <form className="employee-editor" onSubmit={submit}>
    <fieldset className="workforce-fields" disabled={busy}>
      <legend>{remove ? "Remove " + item?.name : (item ? "Edit " : "Add ") + singular[kind]}</legend>
      {!remove && <>
        <label>Name<input name="name" maxLength={150} required defaultValue={item?.name} /></label>
        {kind === "organization" && <label>Business time zone<input name="timezone" required defaultValue={structure.organization.timezone} /></label>}
        {(kind === "departments" || kind === "teams") && !item && <label>Parent branch<select name="branch" required value={branch} onChange={(event) => setBranch(event.target.value)}>
          {structure.branches.map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}</select></label>}
        {kind === "teams" && <label>Department<select key={branch} name="department" defaultValue={item?.department_id ?? ""}>
          <option value="">No department</option>{structure.departments.filter((row) => row.branch_id === branch).map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}</select></label>}
      </>}
      <label>Reason<input name="reason" required maxLength={500} /></label>
      <div className="form-actions"><button className="primary">{remove ? "Confirm removal" : "Save " + singular[kind]}</button>
        <button type="button" onClick={close}>Cancel</button></div>
    </fieldset>
  </form>;
}
