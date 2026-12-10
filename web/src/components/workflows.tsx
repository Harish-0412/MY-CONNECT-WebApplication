"use client";

import { useCallback, useState, type FormEvent } from "react";
import { AlertCircle, CalendarClock, CheckCircle2, ClipboardList, RefreshCw, Settings2 } from "lucide-react";
import { api, type EmployeeSession, type WorkflowPolicy, type WorkflowTask } from "../lib/api";
import { Feedback, PageControls, usePanel } from "./management-panel";
import styles from "./workflows.module.css";

const kindLabels: Record<WorkflowPolicy["kind"], string> = {
  lead_follow_up: "CRM follow-up",
  follow_up: "Call follow-up",
  missed_call_callback: "Missed callback",
};

export default function Workflows({ session, onSessionExpired }: { session: EmployeeSession; onSessionExpired: () => void }) {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("");
  const [kind, setKind] = useState("");
  const [overdue, setOverdue] = useState(false);
  const [branchId, setBranchId] = useState("");
  const [teamId, setTeamId] = useState("");
  const [ownerId, setOwnerId] = useState("");
  const [editing, setEditing] = useState<WorkflowTask | null>(null);
  const [dueAt, setDueAt] = useState("");
  const [assignee, setAssignee] = useState("");
  const canManageTasks = session.permissions.includes("telephony.tasks.manage");
  const canManagePolicy = session.permissions.includes("workflow.override");
  const load = useCallback(() => api.workflowTasks(page, { status, kind, overdue, branch_id: branchId, team_id: teamId, owner_id: ownerId }), [page, status, kind, overdue, branchId, teamId, ownerId]);
  const tasks = usePanel(load, onSessionExpired);
  const recipients = usePanel(useCallback(() => canManageTasks ? api.scheduleRecipients() : Promise.resolve([]), [canManageTasks]), onSessionExpired);
  const policies = usePanel(useCallback(() => canManagePolicy ? api.workflowPolicies() : Promise.resolve([]), [canManagePolicy]), onSessionExpired);
  const options = usePanel(useCallback(() => canManagePolicy ? api.workforceOptions() : Promise.resolve(null), [canManagePolicy]), onSessionExpired);
  const rows = tasks.data?.data ?? [];
  const dueCount = rows.filter((task) => task.status === "open" || task.status === "escalated").length;
  const overdueCount = rows.filter((task) => task.is_overdue).length;
  const completedCount = rows.filter((task) => task.status === "completed").length;

  function open(task: WorkflowTask) {
    setEditing(task);
    setDueAt(toLocalInput(task.due_at));
    setAssignee(task.assigned_employee_id ?? "");
  }

  async function saveTask(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!editing) return;
    await tasks.run(async () => {
      await api.updateTelephonyTask(editing.id, {
        due_at: new Date(dueAt).toISOString(),
        ...(canManageTasks ? { assigned_employee_id: assignee || null } : {}),
      });
      return null;
    }, "Work item updated.", () => setEditing(null));
  }

  async function complete(task: WorkflowTask) {
    await tasks.run(async () => { await api.updateTelephonyTask(task.id, { status: "completed" }); return null; },
      "Work item completed.", () => setEditing(null));
  }

  return <div className={styles.workspace}>
    <section className={styles.hero} aria-labelledby="work-heading">
      <div><span className={styles.eyebrow}>LIVE WORKFLOW</span><h2 id="work-heading">Your team’s work, in one place</h2>
        <p>Customer follow-ups, missed calls, and call outcomes share one scoped queue. Deadlines and reminders come from saved rules.</p></div>
      <button type="button" className={styles.refresh} onClick={() => { tasks.refresh(); policies.refresh(); }}><RefreshCw size={16} /> Refresh</button>
    </section>
    <div className={styles.metrics} aria-label="Current page summary">
      <div className={styles.metric}><ClipboardList size={19} /><span><strong>{dueCount}</strong><small>Open on this page</small></span></div>
      <div className={`${styles.metric} ${styles.alertMetric}`}><AlertCircle size={19} /><span><strong>{overdueCount}</strong><small>Overdue on this page</small></span></div>
      <div className={styles.metric}><CheckCircle2 size={19} /><span><strong>{completedCount}</strong><small>Completed on this page</small></span></div>
    </div>
    <section className={styles.card} aria-label="Work queue">
      <div className={styles.cardHead}><div><span className={styles.eyebrow}>OPERATIONS</span><h3>Work queue</h3></div><span className={styles.count}>{tasks.data?.meta.total ?? 0} records</span></div>
      <div className={styles.filters}>
        <label>Status<select value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}><option value="">All statuses</option><option value="open">Open</option><option value="escalated">Escalated</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></label>
        <label>Work type<select value={kind} onChange={(event) => { setKind(event.target.value); setPage(1); }}><option value="">All work</option>{Object.entries(kindLabels).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
        {session.scope.branch_id === null && canManagePolicy && <label>Branch<select value={branchId} onChange={(event) => { setBranchId(event.target.value); setTeamId(""); setPage(1); }}><option value="">All branches</option>{(options.data?.branches ?? []).map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>}
        {canManagePolicy && <label>Team<select value={teamId} onChange={(event) => { setTeamId(event.target.value); setPage(1); }}><option value="">All teams</option>{(options.data?.teams ?? []).filter((team) => !branchId || team.branch_id === branchId).map((team) => <option key={team.id} value={team.id}>{team.name}</option>)}</select></label>}
        {canManageTasks ? <label>Owner<select value={ownerId} onChange={(event) => { setOwnerId(event.target.value); setPage(1); }}><option value="">All owners</option>{(recipients.data ?? []).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}</select></label>
          : <label className={styles.check}><input type="checkbox" checked={ownerId === session.employee_id} onChange={(event) => { setOwnerId(event.target.checked ? session.employee_id : ""); setPage(1); }} /> My work</label>}
        <label className={styles.check}><input type="checkbox" checked={overdue} onChange={(event) => { setOverdue(event.target.checked); setPage(1); }} /> Overdue only</label>
      </div>
      <Feedback error={tasks.error || recipients.error} notice={tasks.notice} />
      <div className={styles.tableWrap}><table><thead><tr><th>Work item</th><th>Owner</th><th>Due / SLA</th><th>Status</th><th>Action</th></tr></thead><tbody>
        {rows.length ? rows.map((task) => <tr key={task.id}>
          <td><strong>{task.title}</strong><small>{kindLabels[task.kind] ?? task.kind}{task.lead_title ? ` · ${task.lead_title}` : ""}</small></td>
          <td>{task.assigned_employee_name ?? "Branch queue"}</td>
          <td><time dateTime={task.due_at}>{new Date(task.due_at).toLocaleString()}</time>{task.sla_due_at && <small>SLA {new Date(task.sla_due_at).toLocaleString()}</small>}</td>
          <td><span className={task.is_overdue ? styles.overdue : styles.status}>{task.is_overdue ? "Overdue" : task.status}</span></td>
          <td><button type="button" className={styles.textButton} onClick={() => open(task)}>Open</button></td>
        </tr>) : <tr><td colSpan={5} className={styles.empty}>No work matches these filters.</td></tr>}
      </tbody></table></div>
      {tasks.data && <PageControls meta={tasks.data.meta} change={setPage} label="Work queue pages" />}
    </section>
    {editing && <section className={styles.card} aria-label="Edit work item"><div className={styles.cardHead}><div><span className={styles.eyebrow}>TASK DETAIL</span><h3>{editing.title}</h3></div><button type="button" className={styles.textButton} onClick={() => setEditing(null)}>Close</button></div>
      <div className={styles.detail}><span>{kindLabels[editing.kind]}</span><span>{editing.branch_name ?? "Organization"}</span><span>{editing.status}</span></div>
      <form className={styles.editor} onSubmit={(event) => void saveTask(event)}><label>Due date and time<input type="datetime-local" value={dueAt} onChange={(event) => setDueAt(event.target.value)} required /></label>
        {canManageTasks && <label>Assigned to<select value={assignee} onChange={(event) => setAssignee(event.target.value)}><option value="">Branch queue</option>{(recipients.data ?? []).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}</select></label>}
        <div className={styles.actions}><button type="submit" disabled={tasks.busy}>Save changes</button>{editing.status !== "completed" && <button type="button" className={styles.secondary} disabled={tasks.busy} onClick={() => void complete(editing)}>Mark complete</button>}</div>
      </form></section>}
    {canManagePolicy && <PolicyEditor policies={policies.data ?? []} branches={options.data?.branches ?? []} ownBranch={session.scope.branch_id} error={policies.error || options.error} onSaved={() => policies.refresh()} onSessionExpired={onSessionExpired} />}
  </div>;
}

function PolicyEditor({ policies, branches, ownBranch, error, onSaved, onSessionExpired }: {
  policies: WorkflowPolicy[]; branches: { id: string; name: string }[]; ownBranch: string | null;
  error: string; onSaved: () => void; onSessionExpired: () => void;
}) {
  const [kind, setKind] = useState<WorkflowPolicy["kind"]>("lead_follow_up");
  const [branchId, setBranchId] = useState(ownBranch ?? "");
  const [notice, setNotice] = useState("");
  const [saveError, setSaveError] = useState("");
  const [busy, setBusy] = useState(false);
  const current = policies.find((policy) => policy.kind === kind && policy.branch_id === (ownBranch ?? (branchId || null)));
  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setBusy(true); setNotice(""); setSaveError("");
    try {
      await api.saveWorkflowPolicy({
        kind, branch_id: ownBranch ?? (branchId || null),
        due_after_minutes: Number(form.get("due")), sla_after_minutes: Number(form.get("sla")),
        reminder_before_minutes: form.get("reminder") === "" ? null : Number(form.get("reminder")),
        assignment_mode: kind === "lead_follow_up" ? String(form.get("assignment")) as WorkflowPolicy["assignment_mode"] : "manual",
        reason: String(form.get("reason") ?? "").trim(),
      });
      setNotice("Rule saved. New work will use these deadlines."); onSaved();
    } catch (cause) {
      if (cause instanceof Error && "status" in cause && cause.status === 401) onSessionExpired();
      else setSaveError(cause instanceof Error ? cause.message : "Could not save the rule.");
    } finally { setBusy(false); }
  }
  return <section className={styles.card} aria-labelledby="rules-heading"><div className={styles.cardHead}><div><span className={styles.eyebrow}>CONFIGURATION</span><h3 id="rules-heading"><Settings2 size={19} /> Assignment and SLA rules</h3></div><span className={styles.count}>{policies.length} saved</span></div>
    <p className={styles.help}>Rules apply to new tasks in their branch. Organization rules cover branches without a more specific rule.</p>
    <Feedback error={error || saveError} notice={notice} />
    <div className={styles.policyGrid}><div className={styles.policyList}>{policies.length ? policies.map((policy) => <div key={policy.id} className={styles.policy}><strong>{kindLabels[policy.kind]}</strong><small>{branches.find((branch) => branch.id === policy.branch_id)?.name ?? "Organization"} · due after {policy.due_after_minutes} min · SLA +{policy.sla_after_minutes} min</small></div>) : <div className={styles.policy}><CalendarClock size={20} /><strong>No rules saved</strong><small>Set a rule to start automatic lead work and reminders.</small></div>}</div>
      <form className={styles.policyForm} key={`${kind}-${branchId}-${current?.id ?? "new"}`} onSubmit={(event) => void save(event)}>
        <label>Work type<select value={kind} onChange={(event) => setKind(event.target.value as WorkflowPolicy["kind"])}>{Object.entries(kindLabels).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
        {ownBranch === null && <label>Scope<select value={branchId} onChange={(event) => setBranchId(event.target.value)}><option value="">All branches</option>{branches.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>}
        <label>Due after (minutes)<input name="due" type="number" min={0} max={43200} defaultValue={current?.due_after_minutes ?? 0} required /></label>
        <label>SLA after due (minutes)<input name="sla" type="number" min={0} max={43200} defaultValue={current?.sla_after_minutes ?? 0} required /></label>
        <label>Remind before due (minutes)<input name="reminder" type="number" min={0} max={43200} defaultValue={current?.reminder_before_minutes ?? ""} placeholder="No reminder" /></label>
        {kind === "lead_follow_up" && <label>New lead assignment<select name="assignment" defaultValue={current?.assignment_mode ?? "manual"}><option value="manual">Leave in branch queue</option><option value="round_robin">Round robin</option></select></label>}
        <label>Reason for this change<input name="reason" required minLength={3} maxLength={500} placeholder="Why is this rule needed?" /></label>
        <button type="submit" disabled={busy}>Save rule</button>
      </form></div>
  </section>;
}

function toLocalInput(iso: string): string {
  const date = new Date(iso);
  return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}
