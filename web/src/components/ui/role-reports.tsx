"use client";

import { ArrowUpRight, BarChart3, Building2, CalendarClock, CircleAlert, Contact, Lock, PhoneCall, ShieldCheck, Users } from "lucide-react";
import { useEffect, useState } from "react";
import { api, ApiError, type AvailabilityOverview, type EmployeeSession, type WorkspaceDashboard } from "../../lib/api";
import { roleLabels } from "../../lib/workspace-labels";
import Link from "../app-link";
import styles from "./role-reports.module.css";

export default function RoleReports({
  session,
  revision,
  onSessionExpired,
}: {
  session: EmployeeSession;
  revision: object | null;
  onSessionExpired: () => void;
}) {
  const [data, setData] = useState<WorkspaceDashboard | null>(null);
  const [availability, setAvailability] = useState<AvailabilityOverview | null>(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const isSuperAdmin = session.role === "super_admin";
  const canReadTelephony = session.permissions.includes("telephony.read");

  useEffect(() => {
    const controller = new AbortController();
    void api.dashboard(controller.signal).then((dashboard) => {
      if (!controller.signal.aborted) {
        setData(dashboard);
        setFailed(false);
      }
    }).catch((cause) => {
      if (controller.signal.aborted) return;
      if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else setFailed(true);
    });
    if (canReadTelephony) {
      void api.telephonyAvailability().then((overview) => {
        if (!controller.signal.aborted) setAvailability(overview);
      }).catch(() => { /* Keep reports working even if availability snapshot is unavailable. */ });
    }
    return () => controller.abort();
  }, [session, revision, attempt, canReadTelephony, onSessionExpired]);

  if (failed) {
    return (
      <div role="alert" className={styles.loadNotice}>
        <p>Reporting figures are temporarily unavailable.</p>
        <button type="button" onClick={() => { setFailed(false); setAttempt((n) => n + 1); }}>Retry</button>
      </div>
    );
  }
  if (!data) {
    return <div className={styles.loadNotice} role="status">Loading {isSuperAdmin ? "organization reporting" : "branch reports"}…</div>;
  }

  const ops = data.operations ?? {
    leads_in_scope: data.enquiries?.total ?? 0,
    unassigned_leads: 0,
    tasks_due_today: 0,
    overdue_tasks: 0,
    active_calls: 0,
    pending_dispositions: 0,
    leads: [],
    tasks: [],
    recent_calls: [],
  };
  const health = ops.calling_health ?? {
    calls_today: 0, answered_today: 0, missed_or_failed_today: 0,
    active_calls: ops.active_calls ?? 0, pending_dispositions: ops.pending_dispositions ?? 0,
  };
  const alerts = ops.alerts ?? {
    pending_invitations: data.people?.invited ?? 0, open_privacy_requests: 0,
    recent_audit_count: 0, recent_audit: [], unread_notifications: 0, recent_notifications: [],
  };
  const branches = ops.breakdowns?.branches ?? [];
  const teams = ops.breakdowns?.teams ?? [];
  const members = ops.breakdowns?.members ?? [];
  const activity = data.enquiries?.activity ?? [];
  const maxDayCount = Math.max(1, ...activity.map((item) => item.count));
  const dayFmt = new Intl.DateTimeFormat(undefined, { day: "numeric", timeZone: "UTC" });
  const dateFmt = new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric", hour: "numeric", minute: "2-digit", timeZone: data.timezone });

  return (
    <div className={styles.root}>
      <section className={styles.hero} aria-labelledby="reports-hero-title">
        <div>
          <p className={styles.eyebrow}>{isSuperAdmin ? "Organization reporting" : "Branch reports"}</p>
          <h2 id="reports-hero-title">
            {isSuperAdmin ? `${session.scope.organization_name} operational report` : `${session.scope.branch_name ?? "Branch"} operational report`}
          </h2>
          <p>
            {isSuperAdmin
              ? "Compare branch pipeline health, calling volume, staffing activation, and governance alerts across the organization."
              : "Review your branch pipeline, team workload, overdue callbacks, call outcomes, and staffing invitations."}
          </p>
        </div>
        <div className={styles.heroActions}>
          {isSuperAdmin ? (
            <>
              <Link href="/organization" className={styles.heroLink}>Branches <ArrowUpRight size={14} /></Link>
              {session.permissions.includes("governance.audit.read") && <Link href="/#audit" className={styles.heroLink}>Audit <ArrowUpRight size={14} /></Link>}
            </>
          ) : (
            <>
              <Link href="/organization#workforce" className={styles.heroLink}>Staff <ArrowUpRight size={14} /></Link>
              <Link href="/#assignments" className={styles.heroLink}>Assignments <ArrowUpRight size={14} /></Link>
            </>
          )}
        </div>
      </section>

      <section className={styles.metrics} aria-label="Reporting summary totals">
        <Link href="/#customers" className={styles.metric}>
          <span className={styles.metricTop}><span>{isSuperAdmin ? "Organization leads" : "Branch pipeline"}</span><Contact size={16} /></span>
          <strong>{(ops.leads_in_scope ?? 0).toLocaleString()}</strong>
          <small>{(data.enquiries?.contacts ?? 0).toLocaleString()} distinct contacts</small>
        </Link>
        <Link href="/#assignments" className={styles.metric}>
          <span className={styles.metricTop}><span>Unassigned work</span><Users size={16} /></span>
          <strong>{(ops.unassigned_leads ?? 0).toLocaleString()}</strong>
          <small>Waiting for assignment</small>
        </Link>
        <Link href="/#telephony/callbacks" className={styles.metric}>
          <span className={styles.metricTop}><span>Overdue callbacks</span><CircleAlert size={16} /></span>
          <strong>{(ops.overdue_tasks ?? 0).toLocaleString()}</strong>
          <small>{(ops.tasks_due_today ?? 0).toLocaleString()} due today</small>
        </Link>
        <Link href="/#telephony/calls" className={styles.metric}>
          <span className={styles.metricTop}><span>Calls today</span><PhoneCall size={16} /></span>
          <strong>{(health.calls_today ?? 0).toLocaleString()}</strong>
          <small>{(health.answered_today ?? 0).toLocaleString()} answered · {(health.missed_or_failed_today ?? 0).toLocaleString()} missed/failed</small>
        </Link>
        <Link href="/#telephony" className={styles.metric}>
          <span className={styles.metricTop}><span>Pending outcomes</span><CalendarClock size={16} /></span>
          <strong>{(health.pending_dispositions ?? 0).toLocaleString()}</strong>
          <small>{(health.active_calls ?? 0).toLocaleString()} live call(s) now</small>
        </Link>
        <Link href="/organization#workforce" className={styles.metric}>
          <span className={styles.metricTop}><span>Active staff</span><ShieldCheck size={16} /></span>
          <strong>{(data.people?.active ?? 0).toLocaleString()}</strong>
          <small>{(data.people?.invited ?? 0).toLocaleString()} invitation(s) pending</small>
        </Link>
      </section>

      {isSuperAdmin ? (
        <section className={styles.panel} aria-labelledby="branch-comparison-title">
          <header className={styles.panelHeader}>
            <div>
              <p className={styles.kicker}>Branch comparisons</p>
              <h3 id="branch-comparison-title">Performance and backlog by branch</h3>
            </div>
            <Link href="/organization" className={styles.panelLink}>Manage branches <ArrowUpRight size={14} /></Link>
          </header>
          {branches.length ? (
            <div className={styles.tableWrap}>
              <table>
                <thead>
                  <tr>
                    <th scope="col">Branch</th>
                    <th scope="col" className={styles.num}>Active staff</th>
                    <th scope="col" className={styles.num}>Invited</th>
                    <th scope="col" className={styles.num}>Leads</th>
                    <th scope="col" className={styles.num}>Unassigned</th>
                    <th scope="col" className={styles.num}>Overdue callbacks</th>
                    <th scope="col" className={styles.num}>Live calls</th>
                    <th scope="col" className={styles.num}>Calls today</th>
                    <th scope="col" className={styles.num}>Answered</th>
                    <th scope="col" className={styles.num}>Pending outcomes</th>
                  </tr>
                </thead>
                <tbody>
                  {branches.map((branch) => (
                    <tr key={branch.id}>
                      <th scope="row">{branch.name}</th>
                      <td className={styles.num}>{branch.active_staff}</td>
                      <td className={styles.num}>{branch.invited_staff}</td>
                      <td className={styles.num}>{branch.leads_total}</td>
                      <td className={styles.num}>{branch.unassigned_leads}</td>
                      <td className={styles.num}>{branch.overdue_tasks}</td>
                      <td className={styles.num}>{branch.active_calls}</td>
                      <td className={styles.num}>{branch.calls_today}</td>
                      <td className={styles.num}>{branch.answered_today}</td>
                      <td className={styles.num}>{branch.pending_dispositions}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className={styles.empty}>No branches created yet. Open Branches to configure your first branch.</p>
          )}
        </section>
      ) : (
        <section className={styles.panel} aria-labelledby="branch-team-workload-title">
          <header className={styles.panelHeader}>
            <div>
              <p className={styles.kicker}>Team workload</p>
              <h3 id="branch-team-workload-title">Workload and queues across branch teams</h3>
            </div>
            <Link href="/#assignments" className={styles.panelLink}>Open assignments <ArrowUpRight size={14} /></Link>
          </header>
          {teams.length ? (
            <div className={styles.tableWrap}>
              <table>
                <thead>
                  <tr>
                    <th scope="col">Team</th>
                    <th scope="col" className={styles.num}>Staff</th>
                    <th scope="col" className={styles.num}>Open leads</th>
                    <th scope="col" className={styles.num}>Unassigned</th>
                    <th scope="col" className={styles.num}>Overdue callbacks</th>
                    <th scope="col" className={styles.num}>Live calls</th>
                    <th scope="col" className={styles.num}>Pending outcomes</th>
                  </tr>
                </thead>
                <tbody>
                  {teams.map((team) => (
                    <tr key={team.id}>
                      <th scope="row">{team.name}</th>
                      <td className={styles.num}>{team.member_count}</td>
                      <td className={styles.num}>{team.leads_total}</td>
                      <td className={styles.num}>{team.unassigned_leads}</td>
                      <td className={styles.num}>{team.overdue_tasks}</td>
                      <td className={styles.num}>{team.active_calls}</td>
                      <td className={styles.num}>{team.pending_dispositions}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className={styles.empty}>No teams in this branch yet. Open Branch structure to add teams.</p>
          )}
        </section>
      )}

      <div className={styles.gridTwo}>
        <section className={styles.panel} aria-labelledby="report-trend-title">
          <header className={styles.panelHeader}>
            <div>
              <p className={styles.kicker}>Pipeline intake</p>
              <h3 id="report-trend-title">14-day enquiry volume</h3>
              <p>{data.enquiries.total.toLocaleString()} enquiries in scope · {data.timezone.replaceAll("_", " ")}</p>
            </div>
            <BarChart3 size={18} aria-hidden="true" />
          </header>
          <div className={styles.bars} role="img" aria-label="14 day enquiry activity">
            {activity.map((day) => (
              <div key={day.date} className={styles.barCol} title={`${day.date}: ${day.count}`}>
                <div
                  className={styles.barFill}
                  data-empty={day.count === 0}
                  style={{ height: `${Math.max(5, Math.round((day.count / maxDayCount) * 100))}%` }}
                />
                <span>{dayFmt.format(new Date(day.date))}</span>
              </div>
            ))}
          </div>
        </section>

        <section className={styles.panel} aria-labelledby="report-alerts-title">
          <header className={styles.panelHeader}>
            <div>
              <p className={styles.kicker}>{isSuperAdmin ? "Governance & calling health" : "Staffing, calling & privacy"}</p>
              <h3 id="report-alerts-title">{isSuperAdmin ? "Alerts, invitations & trunk health" : "Staffing, invitations & call outcomes"}</h3>
            </div>
          </header>
          <dl className={styles.statList}>
            <div className={styles.statItem}>
              <dt>Pending invitations</dt>
              <dd>{alerts.pending_invitations}</dd>
            </div>
            <div className={styles.statItem}>
              <dt>Open privacy cases</dt>
              <dd>{alerts.open_privacy_requests}</dd>
            </div>
            <div className={styles.statItem}>
              <dt>{isSuperAdmin ? "Audit events (7d)" : "Active / offboarded"}</dt>
              <dd>{isSuperAdmin ? alerts.recent_audit_count : `${data.people.active} / ${data.people.offboarded}`}</dd>
            </div>
            <div className={styles.statItem}>
              <dt>{availability ? "Trunk lines active" : "Call completion"}</dt>
              <dd>
                {availability
                  ? `${availability.traffic.active_calls}/${availability.traffic.account_max_concurrency}`
                  : `${health.answered_today}/${health.calls_today}`}
              </dd>
            </div>
          </dl>
          <ul className={styles.alertList}>
            <li>
              <span>
                <strong>Invitation status</strong>
                <small>{data.people.active} active · {alerts.pending_invitations} invited · {data.people.offboarded} offboarded</small>
              </span>
              <Link href="/organization#workforce" className={styles.panelLink}>Staff <ArrowUpRight size={13} /></Link>
            </li>
            {session.permissions.includes("privacy.read") && (
              <li>
                <span>
                  <strong>Privacy compliance</strong>
                  <small>{alerts.open_privacy_requests === 0 ? "No open privacy requests in scope." : `${alerts.open_privacy_requests} request(s) awaiting review or fulfilment.`}</small>
                </span>
                <Link href="/#privacy" className={styles.panelLink}><Lock size={13} /> Privacy</Link>
              </li>
            )}
            {isSuperAdmin && alerts.recent_audit.map((entry) => (
              <li key={entry.id}>
                <span>
                  <strong>{entry.action}</strong>
                  <small>{entry.actor_role ? roleLabels[entry.actor_role as EmployeeSession["role"]] ?? entry.actor_role : "System"} · {entry.reason || entry.target_type}</small>
                </span>
                <time dateTime={entry.occurred_at}>{dateFmt.format(new Date(entry.occurred_at))}</time>
              </li>
            ))}
          </ul>
        </section>
      </div>

      {!isSuperAdmin && (
        <section className={styles.panel} aria-labelledby="branch-member-workload-title">
          <header className={styles.panelHeader}>
            <div>
              <p className={styles.kicker}>Staff workload</p>
              <h3 id="branch-member-workload-title">Assigned leads, callbacks and call outcomes per member</h3>
            </div>
            <Link href="/organization#workforce" className={styles.panelLink}><Building2 size={14} /> Manage staff</Link>
          </header>
          {members.length ? (
            <div className={styles.tableWrap}>
              <table>
                <thead>
                  <tr>
                    <th scope="col">Member</th>
                    <th scope="col">Role</th>
                    <th scope="col" className={styles.num}>Assigned leads</th>
                    <th scope="col" className={styles.num}>Open callbacks</th>
                    <th scope="col" className={styles.num}>Overdue</th>
                    <th scope="col" className={styles.num}>Pending outcomes</th>
                    <th scope="col" className={styles.num}>Calls today</th>
                    <th scope="col" className={styles.num}>Answered</th>
                  </tr>
                </thead>
                <tbody>
                  {members.map((member) => (
                    <tr key={member.employee_id}>
                      <th scope="row">{member.name}</th>
                      <td>{roleLabels[member.role]}</td>
                      <td className={styles.num}>{member.assigned_leads}</td>
                      <td className={styles.num}>{member.open_tasks}</td>
                      <td className={styles.num}>{member.overdue_tasks}</td>
                      <td className={styles.num}>{member.pending_dispositions}</td>
                      <td className={styles.num}>{member.calls_today}</td>
                      <td className={styles.num}>{member.answered_today}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className={styles.empty}>No active verified employees or team leaders in this branch yet.</p>
          )}
        </section>
      )}
    </div>
  );
}
