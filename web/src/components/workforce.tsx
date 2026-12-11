"use client";

import { UserPlus } from "lucide-react";
import { forwardRef, useEffect, useEffectEvent, useImperativeHandle, useRef, useState, type FormEvent } from "react";
import { api, ApiError, type EmployeeChanges, type EmployeeDetails, type Role, type WorkforceOptions } from "../lib/api";
import { roleLabels } from "../lib/workspace-labels";
import FormField from "./form-field";
import { message } from "./identity-forms";
import InvitationLink from "./invitation-link";
import styles from "./workforce.module.css";

const statusLabels = { invited: "Invited", active: "Active", offboarded: "Offboarded" };
const endpointPattern = /^(?:\+[1-9][0-9]{6,14}|sip:[A-Za-z0-9._+%-]+@[A-Za-z0-9.-]+(?::[0-9]{1,5})?)$/i;
const endpointHelp = "Use the country code and start with +. Example: +918047286302. Or use a SIP address: sip:desk@example.com.";
const endpointErrorText = "Enter the number with + and the country code, for example +918047286302. Remove spaces, dashes and brackets.";

function cleanEndpoint(value: string) {
  return value.replace(/[\s()\-.]/g, "");
}

const roleHelp: Record<Role, string> = {
  super_admin: "Full organization access and administrator controls.",
  branch_admin: "Manages people and work across one branch.",
  team_leader: "Coordinates one team and its assignments.",
  employee: "Works within one team and sees their own assigned work.",
};

export type WorkforceHandle = {
  openInvite: (branchId?: string, teamId?: string) => void;
  openEmployee: (id: string) => void;
};

type WorkforceProps = {
  onSessionExpired: () => void;
  change: { employee_id: string } | null;
  onChanged?: () => void;
};

const Workforce = forwardRef<WorkforceHandle, WorkforceProps>(function Workforce({ onSessionExpired, change, onChanged }, ref) {
  const sectionRef = useRef<HTMLElement>(null);
  const [options, setOptions] = useState<WorkforceOptions | null>(null);
  const [directory, setDirectory] = useState<Awaited<ReturnType<typeof api.employees>> | null>(null);
  const [editing, setEditing] = useState<EmployeeDetails | "invite" | null>(null);
  const [inviteKey, setInviteKey] = useState(0);
  const [invitePreset, setInvitePreset] = useState<{ branchId?: string; teamId?: string } | null>(null);
  const [pending, setPending] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [deactivationReason, setDeactivationReason] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [invitation, setInvitation] = useState<{ name: string; token: string } | null>(null);
  const [lastInvite, setLastInvite] = useState<{ id: string; name: string; email: string; role: Role } | null>(null);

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
        setLastInvite({ id: created.id, name: changes.name, email, role: changes.role });
        setNotice(created.invitation_mailed
          ? "Invitation email sent."
          : "The invitation email could not be sent. Copy the activation link and send it to the person.");
        setEditing(null);
      } else if (editing) {
        await api.updateEmployee(editing.id, { ...changes, revision: editing.revision });
        setEditing(await api.employee(editing.id));
        setNotice("Employee updated.");
      }
      setDirectory(await api.employees(directory?.meta.page));
      onChanged?.();
    });
  }

  function open(id: string, scroll = false) {
    if (scroll) sectionRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
    void run(async () => {
      setConfirming(false);
      setDeactivationReason("");
      setEditing(await api.employee(id));
    });
  }

  function openInviteForm(branchId?: string, teamId?: string, scroll = false) {
    setError("");
    setNotice("");
    setConfirming(false);
    setInvitePreset(branchId || teamId ? { branchId, teamId } : null);
    setInviteKey((value) => value + 1);
    setEditing("invite");
    if (scroll) sectionRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  useImperativeHandle(ref, () => ({
    openInvite: (branchId?: string, teamId?: string) => openInviteForm(branchId, teamId, true),
    openEmployee: (id: string) => open(id, true),
  }));

  const detail = editing === "invite" ? null : editing;
  return (
    <section ref={sectionRef} className={styles.panel} id="workforce" aria-labelledby="workforce-title">
      <header className={styles.header}>
        <div>
          <h2 id="workforce-title">Employee management</h2>
          <p>Manage invitations, team memberships, roles, and call extensions.</p>
        </div>
        {options && (
          <button
            type="button"
            className={styles.primaryBtn}
            disabled={pending || options.branches.length === 0}
            onClick={() => openInviteForm()}
          >
            <UserPlus size={16} aria-hidden="true" />
            Invite employee
          </button>
        )}
      </header>

      {error && <p className="form-feedback error" role="alert">{error}</p>}
      {notice && <p className="form-feedback" role="status">{notice}</p>}

      {lastInvite && (
        <div className={styles.inviteBanner}>
          <div>
            <strong>{lastInvite.name} was added as {roleLabels[lastInvite.role]}.</strong>
            <p>An activation email with the role and employee ID was queued for {lastInvite.email}.</p>
            <small>Employee ID · {lastInvite.id}</small>
          </div>
          <button
            type="button"
            className={styles.secondaryBtn}
            disabled={pending}
            onClick={() => { setLastInvite(null); openInviteForm(); }}
          >
            Invite another member
          </button>
        </div>
      )}

      {invitation && <InvitationLink name={invitation.name} token={invitation.token} />}
      {options && options.branches.length === 0 && <p className={styles.empty}>Add a branch and team before inviting staff.</p>}

      {options && editing && (
        <div className={styles.editor}>
          <div className={styles.editorHead}>
            <h3>{detail ? detail.name : "New employee invitation"}</h3>
            <button type="button" className={styles.secondaryBtn} disabled={pending} onClick={() => setEditing(null)}>
              Close employee details
            </button>
          </div>
          <EmployeeForm
            key={detail ? `${detail.id}:${detail.revision}` : `invite:${inviteKey}`}
            options={options}
            detail={detail}
            preset={detail ? null : invitePreset}
            disabled={pending || detail?.status === "offboarded"}
            save={save}
          />
          {detail && (
            <>
              <dl className={styles.metaGrid}>
                <div><dt>Status</dt><dd>{statusLabels[detail.status]}</dd></div>
                <div><dt>Extension</dt><dd>{detail.extension ?? "Unassigned"}</dd></div>
                {detail.restrictions && typeof detail.restrictions.summary === "string" && (
                  <div><dt>Restrictions</dt><dd>{detail.restrictions.summary}</dd></div>
                )}
                {detail.access_points && detail.access_points.length > 0 && (
                  <div><dt>Access points</dt><dd>{detail.access_points.join(", ")}</dd></div>
                )}
              </dl>
              {detail.memberships.length > 0 && (
                <div className={styles.history}>
                  <h4>Membership history</h4>
                  <ul>
                    {detail.memberships.map((membership) => (
                      <li key={membership.started_at}>
                        {roleLabels[membership.role]} · {options.branches.find(({ id }) => id === membership.branch_id)?.name ?? "Organization"}
                        {membership.team_id ? " · " + (options.teams.find(({ id }) => id === membership.team_id)?.name ?? "Team") : ""}
                        {" · "}<time dateTime={membership.started_at}>{new Date(membership.started_at).toLocaleString()}</time>
                        {" — "}{membership.ended_at ? <time dateTime={membership.ended_at}>{new Date(membership.ended_at).toLocaleString()}</time> : "Current"}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
              {confirming && (
                <FormField id="deactivation-reason" label="Deactivation reason">
                  <input
                    id="deactivation-reason"
                    maxLength={500}
                    value={deactivationReason}
                    onChange={(event) => setDeactivationReason(event.target.value)}
                  />
                </FormField>
              )}
              <div className={styles.actions}>
                {detail.status === "invited" && (
                  <button
                    type="button"
                    className={styles.secondaryBtn}
                    disabled={pending}
                    onClick={() => void run(async () => {
                      const sent = await api.resendInvitation(detail.id);
                      setInvitation(sent.invitation_token ? { name: detail.name, token: sent.invitation_token } : null);
                      setNotice(sent.invitation_mailed
                        ? "Replacement invitation email sent."
                        : "The invitation email could not be sent. Copy the activation link and send it to the person.");
                    })}
                  >
                    Resend invitation
                  </button>
                )}
                {detail.status !== "offboarded" && (
                  <button
                    type="button"
                    disabled={pending || (confirming && !deactivationReason.trim())}
                    className={styles.dangerBtn}
                    onClick={() => {
                      if (!confirming) { setConfirming(true); return; }
                      void run(async () => {
                        await api.deactivateEmployee(detail.id, detail.revision, deactivationReason.trim());
                        setConfirming(false);
                        setDeactivationReason("");
                        setEditing(await api.employee(detail.id));
                        setDirectory(await api.employees(directory?.meta.page));
                        setNotice("Employee deactivated.");
                        onChanged?.();
                      });
                    }}
                  >
                    {confirming ? "Confirm deactivation" : "Deactivate employee"}
                  </button>
                )}
                {confirming && (
                  <button type="button" className={styles.secondaryBtn} disabled={pending} onClick={() => setConfirming(false)}>
                    Cancel deactivation
                  </button>
                )}
              </div>
            </>
          )}
        </div>
      )}

      {directory?.data.length ? (
        <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Manageable employees">
          <table className={styles.table}>
            <caption className="visually-hidden">Manageable employees</caption>
            <thead>
              <tr>
                <th scope="col">Name</th>
                <th scope="col">Role</th>
                <th scope="col">Branch</th>
                <th scope="col">Team</th>
                <th scope="col">Extension</th>
                <th scope="col">Status</th>
              </tr>
            </thead>
            <tbody>
              {directory.data.map((row) => (
                <tr key={row.id}>
                  <th scope="row">
                    <button type="button" className={styles.nameButton} disabled={pending} onClick={() => open(row.id)}>
                      {row.name}
                    </button>
                  </th>
                  <td>{roleLabels[row.role]}</td>
                  <td>{options?.branches.find(({ id }) => id === row.branch_id)?.name ?? "—"}</td>
                  <td>{row.team_id ? options?.teams.find(({ id }) => id === row.team_id)?.name ?? "—" : "—"}</td>
                  <td>{row.extension ?? "—"}</td>
                  <td>{statusLabels[row.status]}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <p className={styles.empty}>{directory ? "No employees in your management scope yet." : "Loading employees…"}</p>
      )}

      {directory && directory.meta.total > directory.meta.per_page && (
        <nav className={styles.pagination} aria-label="Employee pages">
          <button
            type="button"
            disabled={pending || directory.meta.page <= 1}
            onClick={() => void run(async () => setDirectory(await api.employees(directory.meta.page - 1)))}
          >
            Previous
          </button>
          <span>Page {directory.meta.page}</span>
          <button
            type="button"
            disabled={pending || directory.meta.page * directory.meta.per_page >= directory.meta.total}
            onClick={() => void run(async () => setDirectory(await api.employees(directory.meta.page + 1)))}
          >
            Next
          </button>
        </nav>
      )}
    </section>
  );
});

export default Workforce;

function EmployeeForm({ options, detail, preset, disabled, save }: {
  options: WorkforceOptions;
  detail: EmployeeDetails | null;
  preset: { branchId?: string; teamId?: string } | null;
  disabled: boolean;
  save: (changes: EmployeeChanges, email: string) => Promise<void>;
}) {
  const [role, setRole] = useState<Role | "">(detail?.role ?? "");
  const [branch, setBranch] = useState(detail?.branch_id ?? preset?.branchId ?? "");
  const [team, setTeam] = useState(detail?.team_id ?? preset?.teamId ?? "");
  const [name, setName] = useState(detail?.name ?? "");
  const [email, setEmail] = useState(detail?.email ?? "");
  const [endpoint, setEndpoint] = useState(detail?.endpoint ?? "");
  const [manualDial, setManualDial] = useState(detail?.manual_dial_enabled ?? false);
  const [endpointError, setEndpointError] = useState("");
  const teams = options.teams.filter((item) => item.branch_id === branch);
  const requiresTeam = role !== "" && options.team_required_roles.includes(role);
  const branchName = options.branches.find((item) => item.id === branch)?.name;
  const teamName = teams.find((item) => item.id === team)?.name;

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!role) return;
    const values = new FormData(event.currentTarget);
    const cleanedEndpoint = cleanEndpoint(endpoint);
    if (cleanedEndpoint && !endpointPattern.test(cleanedEndpoint)) {
      setEndpointError(endpointErrorText);
      return;
    }
    await save({
      name: String(values.get("name")).trim(), role, branch_id: branch,
      team_id: requiresTeam ? team || null : null,
      endpoint: cleanedEndpoint || null,
      manual_dial_enabled: manualDial,
      ...(detail ? { reason: String(values.get("reason")).trim() || undefined } : {}),
    }, String(values.get("email") ?? "").trim().toLowerCase());
  }

  return (
    <form onSubmit={(event) => void submit(event)}>
      <fieldset disabled={disabled} className={styles.fields}>
        <FormField id="employee-name" label="Full name">
          <input id="employee-name" name="name" required value={name} onChange={(event) => setName(event.target.value)} autoComplete="name" />
        </FormField>
        <FormField id="employee-email" label="Employee email">
          <input id="employee-email" name="email" type="email" required readOnly={Boolean(detail)} value={email} onChange={(event) => setEmail(event.target.value)} autoComplete="email" />
          {!detail && <small>The activation link and assigned role will be sent here.</small>}
        </FormField>
        <FormField id="employee-role" label="Role">
          <select id="employee-role" required value={role} onChange={(event) => setRole(event.target.value as Role)}>
            <option value="">Select role</option>
            {options.roles.map((item) => <option key={item} value={item}>{roleLabels[item]}</option>)}
          </select>
          {role && <small>{roleHelp[role]} {requiresTeam ? "Choose a branch and team." : "Choose a branch."}</small>}
        </FormField>
        <FormField id="employee-branch" label="Branch">
          <select id="employee-branch" required value={branch} onChange={(event) => { setBranch(event.target.value); setTeam(""); }}>
            <option value="">Select branch</option>
            {options.branches.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
          </select>
        </FormField>
        {requiresTeam && (
          <FormField id="employee-team" label="Team">
            <select id="employee-team" required value={team} onChange={(event) => setTeam(event.target.value)}>
              <option value="">Select team</option>
              {teams.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
            </select>
            {branch && teams.length === 0 && <small>No teams in this branch. Create a team in Organization structure first.</small>}
          </FormField>
        )}
        <FormField id="employee-endpoint" label="Call endpoint">
          <input
            id="employee-endpoint"
            name="endpoint"
            inputMode="tel"
            value={endpoint}
            aria-describedby="endpoint-format"
            aria-invalid={endpointError ? true : undefined}
            placeholder="+919876543210"
            onChange={(event) => { setEndpoint(event.target.value); setEndpointError(""); }}
          />
          <small id="endpoint-format">Optional. Member&apos;s personal mobile or SIP number that rings first on outbound calls (not the ExoPhone). {endpointHelp}</small>
          {endpointError && <small className="field-error" role="alert">{endpointError}</small>}
        </FormField>
        <FormField id="employee-manual-dial" label="Manual dialing access">
          <label htmlFor="employee-manual-dial"><input id="employee-manual-dial" type="checkbox" checked={manualDial} onChange={(event) => setManualDial(event.target.checked)} /> Allow this person to dial numbers outside assigned CRM leads</label>
          <small>Assigned lead calls remain available without this grant. An account setting may still disable manual dialing for everyone.</small>
        </FormField>
        {detail && (
          <FormField id="employee-reason" label="Reason for access or endpoint change">
            <input id="employee-reason" name="reason" maxLength={500} />
          </FormField>
        )}
        {!detail && (
          <div className={styles.review} aria-live="polite">
            <strong>Review invitation</strong>
            <p>{name.trim() || "Member name"} · {email.trim() || "Email address"}</p>
            <p>{role ? roleLabels[role] : "Choose a role"} · {branchName || "Choose a branch"}{requiresTeam ? " · " + (teamName || "Choose a team") : ""}</p>
            <small>A unique employee ID is created when you send. The member receives their ID, role, workspace scope, and a one-time activation link by email.</small>
          </div>
        )}
        <div className={styles.submitRow}>
          <button className={styles.primaryBtn} type="submit" disabled={!role || !branch || (requiresTeam && !team)}>
            {detail ? "Save changes" : "Send invitation"}
          </button>
        </div>
      </fieldset>
    </form>
  );
}
