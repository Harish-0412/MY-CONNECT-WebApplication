"use client";

import { useCallback, useState } from "react";
import { api, ApiError, type CrmAssignmentOwner, type CrmQueueLead, type Role } from "../lib/api";
import { message } from "./identity-forms";
import { Feedback, PageControls, usePanel } from "./management-panel";

export default function Assignments({ role, ownBranch, ownTeam, onSessionExpired }: { role?: Role; ownBranch: string | null; ownTeam: string | null; onSessionExpired: () => void }) {
  const options = usePanel(useCallback(() => ownTeam ? Promise.resolve(null) : api.workforceOptions(), [ownTeam]), onSessionExpired);
  const [branch, setBranch] = useState(ownBranch ?? "");
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<Record<string, number>>({});
  const [employee, setEmployee] = useState("");
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const scoped = branch || ownBranch || options.data?.branches[0]?.id || "";
  const load = useCallback(() => api.queue(page, scoped), [page, scoped]);
  const queue = usePanel(load, onSessionExpired);
  const owners = usePanel(useCallback(() => scoped ? api.assignmentOwners(scoped, ownTeam ?? "") : Promise.resolve([] as CrmAssignmentOwner[]), [scoped, ownTeam]), onSessionExpired);
  const leads = queue.data?.data ?? [];
  const chosen = Object.keys(selected);

  function toggle(lead: CrmQueueLead) {
    setSelected((current) => {
      if (current[lead.id] !== undefined) {
        const next = { ...current };
        delete next[lead.id];
        return next;
      }
      return { ...current, [lead.id]: lead.version };
    });
  }

  async function run(action: "manual" | "round_robin") {
    if (chosen.length === 0) {
      setError("Select at least one lead.");
      return;
    }
    setPending(true);
    setError("");
    setNotice("");
    try {
      if (action === "manual") {
        if (ownTeam && !employee) { setError("Choose a member of your team."); return; }
        const result = await api.assign({ request_id: crypto.randomUUID(), lead_ids: chosen,
          lead_versions: selected, employee_id: employee || null });
        setNotice("Assigned " + result.assigned + (result.assigned === 1 ? " lead." : " leads."));
      } else {
        const result = await api.assignRoundRobin({ request_id: crypto.randomUUID(), branch_id: scoped,
          team_id: ownTeam, lead_ids: chosen, lead_versions: selected });
        setNotice("Distributed " + result.assigned + (result.assigned === 1 ? " lead" : " leads") + (result.distribution?.length
          ? " to " + result.distribution.length + " employees." : "."));
      }
      setSelected({});
      setEmployee("");
      queue.refresh();
    } catch (cause) {
      if (cause instanceof ApiError && cause.status === 409) {
        setSelected({});
        setError("Someone changed a selected lead. The queue is refreshed. Select the work again.");
        queue.refresh();
      } else if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else setError(message(cause));
    } finally {
      setPending(false);
    }
  }

  return <section className="directory" aria-labelledby="assignments-title">
    <header className="section-actions">
      <div>
        <h2 id="assignments-title">Assignment queue</h2>
        {role === "team_leader" && <p>Team queue · Assign or round-robin leads exclusively among verified members of your team.</p>}
      </div>
    </header>
    <div className="management-body">
      {ownBranch === null && <label>Branch<select value={scoped} onChange={(event) => {
        setBranch(event.target.value); setPage(1); setSelected({});
      }}>{options.data?.branches.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}</select></label>}
      <Feedback error={error || options.error || queue.error || owners.error} notice={notice} />
      {owners.data && owners.data.length === 0 && (
        <p className="empty-state">No active verified {ownTeam ? "team members" : "employees"} are eligible to receive work in this scope yet.</p>
      )}
      <div className="section-actions">
        <label htmlFor="assignment-owner">Assign to</label>
        <select id="assignment-owner" value={employee} onChange={(event) => setEmployee(event.target.value)}>
          <option value="">{ownTeam ? "Choose a team member" : "Return to branch queue"}</option>
          {owners.data?.map((owner) => <option key={owner.id} value={owner.id}>{owner.name}</option>)}
        </select>
        <button className="primary" type="button" disabled={pending || chosen.length === 0 || (Boolean(ownTeam) && !employee)} onClick={() => void run("manual")}>Assign selected</button>
        <button type="button" disabled={pending || chosen.length === 0} onClick={() => void run("round_robin")}>Round robin</button>
      </div>
      {queue.data && (leads.length ? <table>
        <caption>Unassigned enquiries</caption>
        <thead><tr><th scope="col">Select</th><th scope="col">Contact</th><th scope="col">Enquiry</th><th scope="col">Branch</th><th scope="col">Opened</th></tr></thead>
        <tbody>{leads.map((lead) => <tr key={lead.id}>
          <td><input type="checkbox" aria-label={"Select " + lead.title} checked={selected[lead.id] !== undefined}
            onChange={() => toggle(lead)} /></td>
          <td>{lead.contact_name}</td>
          <td><a href={"#customers/lead/" + encodeURIComponent(lead.id)}>{lead.title}</a></td>
          <td>{lead.branch}</td>
          <td><time dateTime={lead.created_at}>{new Date(lead.created_at).toLocaleString()}</time></td>
        </tr>)}</tbody>
      </table> : <p className="empty-state">{ownTeam ? "No unassigned enquiries waiting in your team queue." : "No unassigned enquiries in this scope."}</p>)}
      {queue.data && <PageControls meta={queue.data.meta} change={(next) => { setPage(next); setSelected({}); }} label="Queue pages" />}
    </div>
  </section>;
}
