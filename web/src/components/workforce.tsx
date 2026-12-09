"use client";

import { useEffect, useEffectEvent, useState, type FormEvent } from "react";
import { api, ApiError, type EmployeeDetails, type EmployeeChanges, type Role, type WorkforceOptions } from "../lib/api";
import { roleLabels } from "../lib/workspace-labels";
import FormField from "./form-field";
import { message } from "./identity-forms";
import InvitationLink from "./invitation-link";

const statusLabels = { invited: "Invited", active: "Active", offboarded: "Offboarded" };

export default function Workforce({ onSessionExpired, change }: { onSessionExpired: () => void; change: { employee_id: string } | null }) {
  const [options, setOptions] = useState<WorkforceOptions | null>(null);
  const [directory, setDirectory] = useState<Awaited<ReturnType<typeof api.employees>> | null>(null);
  const [editing, setEditing] = useState<EmployeeDetails | "invite" | null>(null);
  const [pending, setPending] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [deactivationReason, setDeactivationReason] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [invitation, setInvitation] = useState<{ name: string; token: string } | null>(null);

  useEffect(() => {
    let mounted = true;
    Promise.all([api.workforceOptions(), api.employees()]).then(([available, employees]) => {
      if (mounted) { setOptions(available); setDirectory(employees); }
    }).catch((cause) => {
      if (!mounted) return;
      if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else setError(message(cause));
    });
    return () => { mounted = false; };
  }, [onSessionExpired]);

  const currentPage = useEffectEvent(() => directory?.meta.page);
  const changedDetail = useEffectEvent((id: string) => editing && editing !== "invite" && editing.id === id);
  useEffect(() => {
    if (!change) return;
    let current = true;
    async function refresh(id: string) {
      try {
        const list = await api.employees(currentPage());
        if (!current) return;
        setDirectory(list);
        if (changedDetail(id)) {
          const fresh = await api.employee(id);
          if (current && changedDetail(id)) setEditing(fresh);
        }
      } catch (cause) {
        if (!current) return;
        if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
        else if (cause instanceof ApiError && [403, 404].includes(cause.status) && changedDetail(id)) {
          setEditing(null); setError("This employee is unavailable in your workspace.");
        } else setError(message(cause));
      }
    }
    void refresh(change.employee_id);
    return () => { current = false; };
  }, [change, onSessionExpired]);

  async function run(action: () => Promise<void>) {
    setError("");
    setNotice("");
    setPending(true);
    try { await action(); } catch (failure) {
      let cause = failure;
      if (cause instanceof ApiError && cause.status === 409 && editing && editing !== "invite") {
        try {
          setEditing(await api.employee(editing.id));
          setConfirming(false);
          setDeactivationReason("");
          setDirectory(await api.employees(directory?.meta.page));
          setError("The employee changed. Review the current record before submitting again.");
          return;
        } catch (refreshFailure) { cause = refreshFailure; }
      }
      if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else if (cause instanceof ApiError && [403, 404].includes(cause.status)) {
        setEditing(null); setError("This employee or action is unavailable in your workspace.");
      }
      else setError(message(cause));
    } finally { setPending(false); }
  }

  async function save(changes: EmployeeChanges, email: string) {
    await run(async () => {
      if (editing === "invite") {
        const created = await api.inviteEmployee({ ...changes, email });
        setInvitation(created.invitation_token ? { name: changes.name, token: created.invitation_token } : null);
        setNotice("Invitation queued for delivery.");
        setEditing(null);
      } else if (editing) {
        await api.updateEmployee(editing.id, { ...changes, revision: editing.revision });
        setEditing(await api.employee(editing.id));
        setNotice("Employee updated.");
      }
      setDirectory(await api.employees(directory?.meta.page));
    });
  }

  function open(id: string) {
    void run(async () => {
      setConfirming(false);
      setDeactivationReason("");
      setEditing(await api.employee(id));
    });
  }

  const detail = editing === "invite" ? null : editing;
  return (
    <section className="directory workforce" id="workforce" aria-labelledby="workforce-title">
      <header className="section-actions">
        <div><h2 id="workforce-title">Employee management</h2><p>Manage invitations, memberships, and extensions.</p></div>
        {options && <button type="button" className="primary" disabled={pending || options.branches.length === 0} onClick={() => {
          setError(""); setNotice(""); setConfirming(false); setEditing("invite");
        }}>Invite employee</button>}
      </header>
      {error && <p className="form-feedback error" role="alert">{error}</p>}
      {notice && <p className="form-feedback" role="status">{notice}</p>}
      {invitation && <InvitationLink name={invitation.name} token={invitation.token} />}
      {options && options.branches.length === 0 && <p className="empty-state">Add a branch and team before inviting staff.</p>}
      {options && editing && (
        <div className="employee-editor">
          <div className="section-actions">
            <h3>{detail ? detail.name : "New employee invitation"}</h3>
            <button type="button" disabled={pending} onClick={() => setEditing(null)}>Close employee details</button>
          </div>
          <EmployeeForm key={detail ? detail.id + ":" + detail.revision : "invite"} options={options} detail={detail}
            disabled={pending || detail?.status === "offboarded"} save={save} />
          {detail && (
            <>
              <dl className="profile-meta">
                <div><dt>Status</dt><dd>{statusLabels[detail.status]}</dd></div>
                <div><dt>Extension</dt><dd>{detail.extension ?? "Unassigned"}</dd></div>
              </dl>
              {detail.memberships.length > 0 && (
                <div className="membership-history">
                  <h4>Membership history</h4>
                  <ul>{detail.memberships.map((membership) => (
                    <li key={membership.started_at}>
                      {roleLabels[membership.role]} · {options.branches.find(({ id }) => id === membership.branch_id)?.name ?? "Organization"}
                      {membership.team_id ? " · " + (options.teams.find(({ id }) => id === membership.team_id)?.name ?? "Team") : ""}
                      {" · "}<time dateTime={membership.started_at}>{new Date(membership.started_at).toLocaleString()}</time>
                      {" — "}{membership.ended_at ? <time dateTime={membership.ended_at}>{new Date(membership.ended_at).toLocaleString()}</time> : "Current"}
                    </li>
                  ))}</ul>
                </div>
              )}
              {confirming && <FormField id="deactivation-reason" label="Deactivation reason">
                <input id="deactivation-reason" maxLength={500} value={deactivationReason}
                  onChange={(event) => setDeactivationReason(event.target.value)} />
              </FormField>}
              <div className="form-actions">
                {detail.status === "invited" && <button type="button" disabled={pending} onClick={() => void run(async () => {
                  const sent = await api.resendInvitation(detail.id);
                  setInvitation(sent.invitation_token ? { name: detail.name, token: sent.invitation_token } : null);
                  setNotice("Replacement invitation queued for delivery.");
                })}>Resend invitation</button>}
                {detail.status !== "offboarded" && (
                  <button type="button" disabled={pending || (confirming && !deactivationReason.trim())} className="danger-button" onClick={() => {
                    if (!confirming) { setConfirming(true); return; }
                    void run(async () => {
                      await api.deactivateEmployee(detail.id, detail.revision, deactivationReason.trim());
                      setConfirming(false);
                      setDeactivationReason("");
                      setEditing(await api.employee(detail.id));
                      setDirectory(await api.employees(directory?.meta.page));
                      setNotice("Employee deactivated.");
                    });
                  }}>{confirming ? "Confirm deactivation" : "Deactivate employee"}</button>
                )}
                {confirming && <button type="button" disabled={pending} onClick={() => setConfirming(false)}>Cancel deactivation</button>}
              </div>
            </>
          )}
        </div>
      )}
      {directory?.data.length ? (
        <div className="table-scroll" role="region" tabIndex={0} aria-label="Manageable employees">
          <table>
            <caption className="visually-hidden">Manageable employees</caption>
            <thead><tr><th scope="col">Name</th><th scope="col">Role</th><th scope="col">Branch</th><th scope="col">Extension</th><th scope="col">Status</th></tr></thead>
            <tbody>{directory.data.map((row) => (
              <tr key={row.id}>
                <th scope="row"><button type="button" className="text-button" disabled={pending} onClick={() => open(row.id)}>{row.name}</button></th>
                <td>{roleLabels[row.role]}</td>
                <td>{options?.branches.find(({ id }) => id === row.branch_id)?.name ?? "—"}</td>
                <td>{row.extension ?? "—"}</td><td>{statusLabels[row.status]}</td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      ) : <p className="empty-state">{directory ? "No employees in your management scope yet." : "Loading employees…"}</p>}
      {directory && directory.meta.total > directory.meta.per_page && (
        <nav className="pagination" aria-label="Employee pages">
          <button disabled={pending || directory.meta.page <= 1} onClick={() => void run(async () => setDirectory(await api.employees(directory.meta.page - 1)))}>Previous</button>
          <span>Page {directory.meta.page}</span>
          <button disabled={pending || directory.meta.page * directory.meta.per_page >= directory.meta.total} onClick={() => void run(async () => setDirectory(await api.employees(directory.meta.page + 1)))}>Next</button>
        </nav>
      )}
    </section>
  );
}

function EmployeeForm({ options, detail, disabled, save }: {
  options: WorkforceOptions;
  detail: EmployeeDetails | null;
  disabled: boolean;
  save: (changes: EmployeeChanges, email: string) => Promise<void>;
}) {
  const [role, setRole] = useState<Role | "">(detail?.role ?? "");
  const [branch, setBranch] = useState(detail?.branch_id ?? "");
  const [team, setTeam] = useState(detail?.team_id ?? "");
  const teams = options.teams.filter((item) => item.branch_id === branch);
  const requiresTeam = role !== "" && options.team_required_roles.includes(role);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!role) return;
    const values = new FormData(event.currentTarget);
    await save({
      name: String(values.get("name")), role, branch_id: branch,
      team_id: requiresTeam ? team || null : null,
      endpoint: String(values.get("endpoint")).trim() || null,
      ...(detail ? { reason: String(values.get("reason")).trim() || undefined } : {}),
    }, String(values.get("email") ?? ""));
  }

  return (
    <form onSubmit={(event) => void submit(event)}>
      <fieldset disabled={disabled} className="workforce-fields">
        <FormField id="employee-name" label="Full name"><input id="employee-name" name="name" required defaultValue={detail?.name} /></FormField>
        <FormField id="employee-email" label="Employee email"><input id="employee-email" name="email" type="email" required readOnly={Boolean(detail)} defaultValue={detail?.email} /></FormField>
        <FormField id="employee-role" label="Role">
          <select id="employee-role" required value={role} onChange={(event) => setRole(event.target.value as Role)}>
            <option value="">Select role</option>
            {options.roles.map((item) => <option key={item} value={item}>{roleLabels[item]}</option>)}
          </select>
        </FormField>
        <FormField id="employee-branch" label="Branch">
          <select id="employee-branch" required value={branch} onChange={(event) => { setBranch(event.target.value); setTeam(""); }}>
            <option value="">Select branch</option>
            {options.branches.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
          </select>
        </FormField>
        {requiresTeam && <FormField id="employee-team" label="Team">
          <select id="employee-team" required value={team} onChange={(event) => setTeam(event.target.value)}>
            <option value="">Select team</option>
            {teams.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
          </select>
        </FormField>}
        <FormField id="employee-endpoint" label="Call endpoint">
          <input id="employee-endpoint" name="endpoint" defaultValue={detail?.endpoint ?? ""} aria-describedby="endpoint-format" />
          <small id="endpoint-format">Optional international phone number or SIP address.</small>
        </FormField>
        {detail && <FormField id="employee-reason" label="Reason for access or endpoint change">
          <input id="employee-reason" name="reason" maxLength={500} />
        </FormField>}
        <div><button className="primary" type="submit">{detail ? "Save changes" : "Send invitation"}</button></div>
      </fieldset>
    </form>
  );
}
