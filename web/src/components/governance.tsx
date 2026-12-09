"use client";

import { useCallback, useState, type FormEvent } from "react";
import { api, type Administrator } from "../lib/api";
import { roleLabels } from "../lib/workspace-labels";
import InvitationLink from "./invitation-link";
import { Feedback, PageControls, usePanel } from "./management-panel";

const status = { invited: "Invited", mfa_pending: "Awaiting MFA enrollment", ready: "MFA ready", deactivated: "Deactivated" };
type Action = { type: "invite" } | { type: "resend" | "deactivate"; admin: Administrator };
type Props = { onSessionExpired: () => void };

export function Administrators({ onSessionExpired }: Props) {
  const [page, setPage] = useState(1);
  const [action, setAction] = useState<Action | null>(null);
  const [invitation, setInvitation] = useState<{ name: string; token: string } | null>(null);
  const load = useCallback(() => api.administrators(page), [page]);
  const panel = usePanel(load, onSessionExpired);
  function open(next: Action) { panel.clear(); setInvitation(null); setAction(next); }
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!action) return;
    const form = new FormData(event.currentTarget);
    const reason = String(form.get("reason")).trim();
    const close = () => setAction(null);
    if (action.type === "invite") {
      const result = await panel.run(() => api.inviteAdministrator({ name: String(form.get("name")), email: String(form.get("email")), reason }), "Administrator invitation queued.", close);
      if (result?.invitation_token) setInvitation({ name: String(form.get("name")), token: result.invitation_token });
    } else if (action.type === "resend") {
      const result = await panel.run(() => api.resendAdministrator(action.admin.id, reason), "Administrator invitation queued.", close);
      if (result?.invitation_token) setInvitation({ name: action.admin.name, token: result.invitation_token });
    } else {
      await panel.run(() => api.deactivateAdministrator(action.admin.id, { reason, revision: action.admin.revision }), "Administrator deactivated.", close);
    }
  }
  return <section className="directory" id="administrators" aria-labelledby="administrators-title">
    <header className="section-actions"><h2 id="administrators-title">Administrators</h2>
      <button className="primary" disabled={panel.busy} onClick={() => open({ type: "invite" })}>Invite administrator</button></header>
    <Feedback error={panel.error} notice={panel.notice} />
    {invitation && <InvitationLink name={invitation.name} token={invitation.token} />}
    {action && <form className="employee-editor" onSubmit={submit} key={action.type + (action.type === "invite" ? "" : action.admin.id)}>
      <fieldset className="workforce-fields" disabled={panel.busy}>
        <legend>{action.type === "invite" ? "New Super Admin" : (action.type === "resend" ? "Resend invitation to " : "Deactivate ") + action.admin.name}</legend>
        {action.type === "invite" && <><label>Administrator name<input name="name" required maxLength={150} /></label>
          <label>Administrator email<input type="email" name="email" required maxLength={254} /></label></>}
        <label>Reason<input name="reason" required maxLength={500} /></label>
        <div className="form-actions"><button className="primary">{action.type === "deactivate" ? "Confirm deactivation" : "Send administrator invitation"}</button>
          <button type="button" onClick={() => setAction(null)}>Cancel</button></div>
      </fieldset>
    </form>}
    {panel.data && <><div className="table-scroll"><table><caption className="visually-hidden">Organization administrators</caption>
      <thead><tr><th>Name</th><th>Email</th><th>Enrollment</th><th>Actions</th></tr></thead>
      <tbody>{panel.data.data.map((admin) => <tr key={admin.id}><th scope="row">{admin.name}</th><td>{admin.email}</td><td>{status[admin.status]}</td>
        <td><div className="form-actions">{admin.status === "invited" && <button disabled={panel.busy} onClick={() => open({ type: "resend", admin })}>Resend invitation</button>}
          {admin.status !== "deactivated" && <button disabled={panel.busy} onClick={() => open({ type: "deactivate", admin })}>Deactivate</button>}</div></td></tr>)}</tbody>
    </table></div>
    <PageControls meta={panel.data.meta} change={(next) => { setAction(null); setPage(next); }} label="Administrator pages" /></>}
    <button className="panel-refresh" disabled={panel.busy} onClick={() => { setAction(null); panel.refresh(); }}>Refresh enrollment states</button>
  </section>;
}

export function Audit({ onSessionExpired }: Props) {
  const [page, setPage] = useState(1);
  const [employee, setEmployee] = useState("");
  const load = useCallback(() => api.audit(page, employee), [page, employee]);
  const panel = usePanel(load, onSessionExpired);
  return <section className="directory" id="audit" aria-labelledby="audit-title">
    <header><h2 id="audit-title">Privileged audit</h2></header>
    <form className="form-actions management-body" onSubmit={(event) => {
      event.preventDefault(); setPage(1); setEmployee(String(new FormData(event.currentTarget).get("employee") ?? "").trim()); panel.refresh();
    }}>
      <label>Target employee ID<input name="employee" maxLength={48} /></label><button>Filter audit</button>
    </form>
    <Feedback error={panel.error} notice="" />
    {panel.data && <>{panel.data.data.length ? <div className="table-scroll"><table><caption className="visually-hidden">Audit trail</caption>
      <thead><tr><th>Action and time</th><th>Actor</th><th>Target</th><th>Scope</th><th>Reason</th></tr></thead><tbody>
      {panel.data.data.map((entry) => <tr key={entry.id}>
        <th scope="row">{entry.action}<small><time dateTime={entry.occurred_at}>{new Date(entry.occurred_at).toLocaleString()}</time></small></th>
        <td>{entry.actor_role ? roleLabels[entry.actor_role] : "System"}<small>{entry.actor_employee_id}</small></td>
        <td>{entry.target_type}<small>{entry.target_id}</small></td>
        <td>{[entry.scope.organization_id, entry.scope.branch_id, entry.scope.team_id].filter(Boolean).join(" / ")}</td><td>{entry.reason}</td>
      </tr>)}</tbody></table></div> : <p className="empty-state">No matching audit entries.</p>}
      <PageControls meta={panel.data.meta} change={setPage} label="Audit pages" /></>}
  </section>;
}
