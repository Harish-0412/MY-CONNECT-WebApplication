"use client";

import { ArrowUpRight, Bell, CalendarClock, CircleAlert, Contact, PhoneCall, ShieldCheck, Users } from "lucide-react";
import type { EmployeeSession, WorkspaceDashboard } from "../../lib/api";
import { roleLabels } from "../../lib/workspace-labels";
import Link from "../app-link";
import styles from "./role-operations.module.css";

const copy = {
  super_admin: {
    eyebrow: "Organization command center",
    title: "Every branch, one clear view",
    description: "Monitor branch comparisons, unassigned work, calling health, invitations, and audit or privacy alerts.",
    scope: "organization",
  },
  branch_admin: {
    eyebrow: "Branch command center",
    title: "Keep your branch moving",
    description: "Track branch pipeline, team workload, overdue callbacks, call outcomes, staffing and invitations.",
    scope: "branch",
  },
  team_leader: {
    eyebrow: "Team command center",
    title: "Guide your team today",
    description: "Balance your team queue, track each member's workload, clear overdue follow-ups and resolve outcomes.",
    scope: "team",
  },
  employee: {
    eyebrow: "My work today",
    title: "Your next conversation starts here",
    description: "Your assigned leads, next callbacks, recent calls and inbox updates are ready in one place.",
    scope: "own",
  },
} as const;

export default function RoleOperations({ session, data }: { session: EmployeeSession; data: WorkspaceDashboard }) {
  const role = session.role;
  const content = copy[role];
  const operations = data.operations ?? {
    leads_in_scope: data.enquiries?.total ?? 0,
    unassigned_leads: 0,
    tasks_due_today: 0,
    overdue_tasks: 0,
    active_calls: 0,
    pending_dispositions: 0,
    leads: data.enquiries?.recent?.map((item) => ({ ...item, owner_name: null })) ?? [],
    tasks: [],
    recent_calls: [],
  };
  const leadsList = operations.leads ?? [];
  const tasksList = operations.tasks ?? [];
  const recentCallsList = operations.recent_calls ?? [];
  const canReadTelephony = session.permissions.includes("telephony.read");
  const canCall = session.permissions.includes("telephony.call");
  const canReadInbox = session.permissions.includes("notification.read");
  const firstName = session.name.trim().split(/\s+/).slice(0, 1)[0] || session.name;

  const health = operations.calling_health ?? {
    calls_today: 0, answered_today: 0, missed_or_failed_today: 0,
    active_calls: operations.active_calls ?? 0, pending_dispositions: operations.pending_dispositions ?? 0,
  };
  const alerts = operations.alerts ?? {
    pending_invitations: data.people?.invited ?? 0, open_privacy_requests: 0,
    recent_audit_count: 0, recent_audit: [], unread_notifications: 0, recent_notifications: [],
  };
  const branches = operations.breakdowns?.branches ?? [];
  const teams = operations.breakdowns?.teams ?? [];
  const members = operations.breakdowns?.members ?? [];

  const isEmployeeWithoutWork = role === "employee"
    && (operations.leads_in_scope ?? 0) === 0
    && (operations.tasks_due_today ?? 0) === 0
    && (operations.overdue_tasks ?? 0) === 0
    && (operations.active_calls ?? 0) === 0
    && (operations.pending_dispositions ?? 0) === 0
    && leadsList.length === 0
    && tasksList.length === 0
    && recentCallsList.length === 0;

  const metrics = role === "employee" ? [
    { label: "My leads", value: operations.leads_in_scope ?? 0, icon: Contact, href: "#customers", detail: "Assigned to you" },
    { label: "Due today", value: operations.tasks_due_today ?? 0, icon: CalendarClock, href: "#telephony/callbacks", detail: "Callbacks and follow-ups" },
    { label: "Overdue", value: operations.overdue_tasks ?? 0, icon: CircleAlert, href: "#telephony/callbacks", detail: "Needs your attention" },
    { label: "Calls awaiting outcome", value: operations.pending_dispositions ?? 0, icon: PhoneCall, href: "#telephony/calls", detail: "Complete the call record" },
  ] : role === "team_leader" ? [
    { label: "Team leads", value: operations.leads_in_scope ?? 0, icon: Contact, href: "#customers", detail: "Across your team" },
    { label: "Team queue", value: operations.unassigned_leads ?? 0, icon: Users, href: "#assignments", detail: "Ready to distribute" },
    { label: "Overdue follow-ups", value: operations.overdue_tasks ?? 0, icon: CalendarClock, href: "#telephony/callbacks", detail: "Team callbacks" },
    { label: "Outcomes pending", value: operations.pending_dispositions ?? 0, icon: PhoneCall, href: "#telephony/calls", detail: "Team calls to review" },
  ] : [
    { label: role === "branch_admin" ? "Branch pipeline" : "All enquiries", value: operations.leads_in_scope ?? 0, icon: Contact, href: "#customers", detail: "Visible in your scope" },
    { label: "Unassigned", value: operations.unassigned_leads ?? 0, icon: Users, href: "#assignments", detail: "Waiting for an owner" },
    { label: "Due today", value: operations.tasks_due_today ?? 0, icon: CalendarClock, href: "#telephony/callbacks", detail: "Upcoming callbacks" },
    { label: "Live calls", value: operations.active_calls ?? 0, icon: PhoneCall, href: "#telephony", detail: "In progress" },
    { label: "Overdue", value: operations.overdue_tasks ?? 0, icon: CircleAlert, href: "#telephony/callbacks", detail: "Needs attention" },
    { label: "Outcomes pending", value: operations.pending_dispositions ?? 0, icon: PhoneCall, href: "#telephony/calls", detail: "Unresolved call records" },
  ];

  const time = new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric", hour: "numeric", minute: "2-digit", timeZone: data.timezone });

  return (
    <div className={styles.root} data-role={role}>
      <section className={styles.hero} aria-labelledby="role-dashboard-title" data-tour="work-hero">
        <div>
          <p className={styles.eyebrow}>{content.eyebrow}</p>
          <h2 id="role-dashboard-title">{role === "employee" ? `Good to see you, ${firstName}.` : content.title}</h2>
          <p>{content.description}</p>
          <div className={styles.heroActions}>
            {role === "employee" && (
              <>
                <Link href="#customers" className={styles.heroAction}>My leads <ArrowUpRight size={14} /></Link>
                {canReadTelephony && <Link href="#telephony/callbacks" className={styles.heroAction}>My callbacks <ArrowUpRight size={14} /></Link>}
                {canReadTelephony && <Link href="#telephony/calls" className={styles.heroAction}>Recent calls <ArrowUpRight size={14} /></Link>}
                {canReadInbox && <Link href="#communications/inbox" className={styles.heroAction}>Inbox{alerts.unread_notifications > 0 ? ` (${alerts.unread_notifications})` : ""} <ArrowUpRight size={14} /></Link>}
              </>
            )}
            {role === "team_leader" && (
              <>
                {session.permissions.includes("crm.assign") && <Link href="#assignments" className={styles.heroAction}>Team queue <ArrowUpRight size={14} /></Link>}
                {canReadTelephony && <Link href="#telephony" className={styles.heroAction}>Team calls <ArrowUpRight size={14} /></Link>}
                <Link href="#customers" className={styles.heroAction}>Team leads <ArrowUpRight size={14} /></Link>
              </>
            )}
            {role === "branch_admin" && (
              <>
                {session.permissions.includes("workforce.manage") && <Link href="/organization#workforce" className={styles.heroAction}>Staff <ArrowUpRight size={14} /></Link>}
                {session.permissions.includes("crm.assign") && <Link href="#assignments" className={styles.heroAction}>Assignments <ArrowUpRight size={14} /></Link>}
                <Link href="#reports" className={styles.heroAction}>Branch reports <ArrowUpRight size={14} /></Link>
              </>
            )}
            {role === "super_admin" && (
              <>
                {session.permissions.includes("structure.read") && <Link href="/organization" className={styles.heroAction}>Branches <ArrowUpRight size={14} /></Link>}
                {session.permissions.includes("governance.manage") && <Link href="#administrators" className={styles.heroAction}>Governance <ArrowUpRight size={14} /></Link>}
                {session.permissions.includes("governance.audit.read") && <Link href="#audit" className={styles.heroAction}>Audit <ArrowUpRight size={14} /></Link>}
                <Link href="#reports" className={styles.heroAction}>Organization reporting <ArrowUpRight size={14} /></Link>
              </>
            )}
          </div>
        </div>
        <span className={styles.scope}>
          {content.scope === "own" ? "Your work"
            : content.scope === "team" ? (session.scope.team_name ?? "Your team")
              : content.scope === "branch" ? (session.scope.branch_name ?? "Your branch")
                : session.scope.organization_name}
        </span>
      </section>

      {isEmployeeWithoutWork && (
        <section className={styles.emptyHero} aria-label="Empty work queue" role="status">
          <div>
            <p className={styles.kicker}>Ready for assignment</p>
            <h3>No work assigned yet</h3>
            <p>
              You are active in {session.scope.team_name ?? "your team"} ({session.scope.branch_name ?? session.scope.organization_name}).
              When a team leader or branch administrator assigns leads or callbacks to you, they will appear here with direct call links.
            </p>
          </div>
          <div className={styles.emptyActions}>
            {canReadTelephony && <Link href="#telephony" className={styles.emptyAction}>Check endpoint &amp; calling</Link>}
            {canReadInbox && <Link href="#communications/inbox" className={styles.emptyAction}>Open Inbox{alerts.unread_notifications > 0 ? ` (${alerts.unread_notifications})` : ""}</Link>}
          </div>
        </section>
      )}

      <section className={styles.metrics} aria-label={`${content.scope} work metrics`} data-tour="work-metrics">
        {metrics.filter((metric) => canReadTelephony || !metric.href.startsWith("#telephony")).map(({ label, value, icon: Icon, href, detail }) => (
          <Link key={label} href={href} className={styles.metric}>
            <span className={styles.metricTop}><span>{label}</span><Icon size={18} aria-hidden="true" /></span>
            <strong>{value.toLocaleString()}</strong>
            <small>{detail}</small>
          </Link>
        ))}
      </section>

      {role === "team_leader" && (
        <section className={styles.panel} aria-labelledby="team-workload-title">
          <header>
            <div>
              <p className={styles.kicker}>Team workload &amp; performance</p>
              <h3 id="team-workload-title">Each member&apos;s queue and today&apos;s call activity</h3>
            </div>
            <Link href="#assignments">Open team queue <ArrowUpRight size={15} /></Link>
          </header>
          {canReadTelephony && (
            <div className={styles.summaryStrip}>
              <div className={styles.summaryBox}><span>Team calls today</span><strong>{health.calls_today}</strong></div>
              <div className={styles.summaryBox}><span>Answered today</span><strong>{health.answered_today}</strong></div>
              <div className={styles.summaryBox}><span>Missed / failed</span><strong>{health.missed_or_failed_today}</strong></div>
              <div className={styles.summaryBox}><span>Live calls now</span><strong>{health.active_calls}</strong></div>
            </div>
          )}
          {members.length ? (
            <div className={styles.tableWrap}>
              <table>
                <thead>
                  <tr>
                    <th scope="col">Member</th>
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
            <p className={styles.empty}>No active team members are assigned to this team yet.</p>
          )}
        </section>
      )}

      {role === "branch_admin" && (
        <div className={styles.columns} data-calling={true}>
          <section className={styles.panel} aria-labelledby="branch-teams-title">
            <header>
              <div>
                <p className={styles.kicker}>Team workload</p>
                <h3 id="branch-teams-title">Teams in {session.scope.branch_name ?? "your branch"}</h3>
              </div>
              <Link href="#reports">Branch reports <ArrowUpRight size={15} /></Link>
            </header>
            {teams.length ? (
              <div className={styles.tableWrap}>
                <table>
                  <thead>
                    <tr>
                      <th scope="col">Team</th>
                      <th scope="col" className={styles.num}>Staff</th>
                      <th scope="col" className={styles.num}>Leads</th>
                      <th scope="col" className={styles.num}>Unassigned</th>
                      <th scope="col" className={styles.num}>Overdue</th>
                      <th scope="col" className={styles.num}>Pending</th>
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
                        <td className={styles.num}>{team.pending_dispositions}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            ) : (
              <p className={styles.empty}>No teams created in this branch yet.</p>
            )}
          </section>
          <section className={styles.panel} aria-labelledby="branch-staffing-title">
            <header>
              <div>
                <p className={styles.kicker}>Staffing, invitations &amp; call outcomes</p>
                <h3 id="branch-staffing-title">Branch readiness</h3>
              </div>
              <Link href="/organization#workforce">Manage staff <ArrowUpRight size={15} /></Link>
            </header>
            <div className={styles.summaryStrip}>
              <div className={styles.summaryBox}><span>Active staff</span><strong>{data.people.active}</strong></div>
              <div className={styles.summaryBox}><span>Invitations pending</span><strong>{alerts.pending_invitations}</strong></div>
              <div className={styles.summaryBox}><span>Calls answered today</span><strong>{health.answered_today} / {health.calls_today}</strong></div>
              <div className={styles.summaryBox}><span>Open privacy cases</span><strong>{alerts.open_privacy_requests}</strong></div>
            </div>
            <ul>
              <li>
                <Link href="/organization#workforce">
                  <span>
                    <strong>Staff directory &amp; onboarding</strong>
                    <small>{data.people.active} active · {alerts.pending_invitations} awaiting activation · {data.people.offboarded} offboarded</small>
                  </span>
                  <Users size={16} aria-hidden="true" />
                </Link>
              </li>
              {session.permissions.includes("privacy.read") && (
                <li>
                  <Link href="#privacy">
                    <span>
                      <strong>Branch privacy queue</strong>
                      <small>{alerts.open_privacy_requests === 0 ? "All branch privacy requests resolved" : `${alerts.open_privacy_requests} open case(s) needing review`}</small>
                    </span>
                    <ShieldCheck size={16} aria-hidden="true" />
                  </Link>
                </li>
              )}
            </ul>
          </section>
        </div>
      )}

      {role === "super_admin" && (
        <div className={styles.columns} data-calling={true}>
          <section className={styles.panel} aria-labelledby="org-branches-title">
            <header>
              <div>
                <p className={styles.kicker}>Branch comparisons</p>
                <h3 id="org-branches-title">Workload and calling across branches</h3>
              </div>
              <Link href="#reports">Organization reporting <ArrowUpRight size={15} /></Link>
            </header>
            {branches.length ? (
              <div className={styles.tableWrap}>
                <table>
                  <thead>
                    <tr>
                      <th scope="col">Branch</th>
                      <th scope="col" className={styles.num}>Staff</th>
                      <th scope="col" className={styles.num}>Leads</th>
                      <th scope="col" className={styles.num}>Unassigned</th>
                      <th scope="col" className={styles.num}>Overdue</th>
                      <th scope="col" className={styles.num}>Live calls</th>
                    </tr>
                  </thead>
                  <tbody>
                    {branches.map((branch) => (
                      <tr key={branch.id}>
                        <th scope="row">{branch.name}</th>
                        <td className={styles.num}>{branch.active_staff}{branch.invited_staff > 0 ? ` (+${branch.invited_staff})` : ""}</td>
                        <td className={styles.num}>{branch.leads_total}</td>
                        <td className={styles.num}>{branch.unassigned_leads}</td>
                        <td className={styles.num}>{branch.overdue_tasks}</td>
                        <td className={styles.num}>{branch.active_calls}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            ) : (
              <p className={styles.empty}>No branches created yet. Open Branches to set up your organization structure.</p>
            )}
          </section>
          <section className={styles.panel} aria-labelledby="org-alerts-title">
            <header>
              <div>
                <p className={styles.kicker}>Calling health, invitations &amp; alerts</p>
                <h3 id="org-alerts-title">Governance and compliance watch</h3>
              </div>
              <Link href="#audit">View audit <ArrowUpRight size={15} /></Link>
            </header>
            <div className={styles.summaryStrip}>
              <div className={styles.summaryBox}><span>Invitations pending</span><strong>{alerts.pending_invitations}</strong></div>
              <div className={styles.summaryBox}><span>Open privacy alerts</span><strong>{alerts.open_privacy_requests}</strong></div>
              <div className={styles.summaryBox}><span>Audit events (7d)</span><strong>{alerts.recent_audit_count}</strong></div>
              <div className={styles.summaryBox}><span>Answered today</span><strong>{health.answered_today} / {health.calls_today}</strong></div>
            </div>
            {alerts.recent_audit.length ? (
              <ul>
                {alerts.recent_audit.slice(0, 3).map((entry) => (
                  <li key={entry.id}>
                    <Link href="#audit">
                      <span>
                        <strong>{entry.action}</strong>
                        <small>{entry.actor_role ? roleLabels[entry.actor_role as EmployeeSession["role"]] ?? entry.actor_role : "System"} · {entry.reason || entry.target_type}</small>
                      </span>
                      <time dateTime={entry.occurred_at}>{time.format(new Date(entry.occurred_at))}</time>
                    </Link>
                  </li>
                ))}
              </ul>
            ) : (
              <p className={styles.empty}>No recent privileged audit alerts recorded.</p>
            )}
          </section>
        </div>
      )}

      <div className={styles.columns} data-calling={canReadTelephony}>
        {canReadTelephony && (
          <section className={styles.panel} aria-labelledby="role-tasks-title" data-tour="work-tasks">
            <header>
              <div>
                <p className={styles.kicker}>Priority queue</p>
                <h3 id="role-tasks-title">{role === "employee" ? "My next callbacks" : "Callbacks and follow-ups"}</h3>
              </div>
              <Link href="#telephony/callbacks">Open callbacks <ArrowUpRight size={15} /></Link>
            </header>
            {tasksList.length ? (
              <ul>
                {tasksList.map((task) => (
                  <li key={task.id}>
                    <Link href={`#telephony/task/${encodeURIComponent(task.id)}`}>
                      <span>
                        <strong>
                          {task.title}
                          {task.is_overdue && <span className={styles.badge}>Overdue</span>}
                        </strong>
                        <small>
                          {task.kind === "missed_call_callback" ? "Missed call callback" : "Follow-up"}
                          {task.contact_name ? ` · ${task.contact_name}` : ""}
                          {role !== "employee" && task.assigned_employee_name ? ` · ${task.assigned_employee_name}` : ""}
                        </small>
                      </span>
                      <time dateTime={task.due_at}>{time.format(new Date(task.due_at))}</time>
                    </Link>
                  </li>
                ))}
              </ul>
            ) : (
              <p className={styles.empty}>
                {role === "employee" ? "No callbacks are assigned to you yet. Your next scheduled callback will appear here." : "No open callbacks in this scope."}
              </p>
            )}
          </section>
        )}

        <section className={styles.panel} aria-labelledby="role-leads-title" data-tour="work-leads">
          <header>
            <div>
              <p className={styles.kicker}>Customer work</p>
              <h3 id="role-leads-title">{role === "employee" ? "My leads" : role === "team_leader" ? "Team leads" : "Recent enquiries"}</h3>
            </div>
            <Link href="#customers">{role === "employee" ? "View My leads" : "Open directory"} <ArrowUpRight size={15} /></Link>
          </header>
          {leadsList.length ? (
            <ul>
              {leadsList.map((lead) => (
                <li key={lead.id} className={styles.rowLinkWrap}>
                  <Link href={`#customers/lead/${encodeURIComponent(lead.id)}`}>
                    <span>
                      <strong>{lead.title}</strong>
                      <small>
                        {lead.contact_name ? `${lead.contact_name} · ` : ""}
                        {role === "employee" ? lead.branch : `${lead.branch} · ${lead.owner_name || "Unassigned"}`}
                      </small>
                    </span>
                    <time dateTime={lead.created_at}>{time.format(new Date(lead.created_at))}</time>
                  </Link>
                  {canCall && role === "employee" && (
                    <Link href={`#telephony/lead/${encodeURIComponent(lead.id)}`} className={styles.inlineCall} aria-label={`Call ${lead.title}`}>
                      <PhoneCall size={13} aria-hidden="true" />
                      Call
                    </Link>
                  )}
                </li>
              ))}
            </ul>
          ) : (
            <p className={styles.empty}>
              {role === "employee" ? "No leads are assigned to you yet." : "No enquiries are visible in this scope yet."}
            </p>
          )}
        </section>
      </div>

      {role === "employee" && canReadInbox && (
        <section className={styles.panel} aria-labelledby="employee-inbox-title">
          <header>
            <div>
              <p className={styles.kicker}>Updates &amp; alerts</p>
              <h3 id="employee-inbox-title">
                Inbox notifications
                {alerts.unread_notifications > 0 && (
                  <span className={`${styles.badge} ${styles.badgeNeutral}`}>{alerts.unread_notifications} unread</span>
                )}
              </h3>
            </div>
            <Link href="#communications/inbox">Open Inbox <ArrowUpRight size={15} /></Link>
          </header>
          {alerts.recent_notifications.length ? (
            <ul>
              {alerts.recent_notifications.map((note) => (
                <li key={note.id}>
                  <Link href={note.action_url?.startsWith("/#") ? note.action_url.slice(1) : (note.action_url || "#communications/inbox")}>
                    <Bell size={16} aria-hidden="true" />
                    <span>
                      <strong>
                        {note.title}
                        {note.unread && <span className={`${styles.badge} ${styles.badgeNeutral}`}>Unread</span>}
                      </strong>
                      <small>{note.category.replaceAll("_", " ")}</small>
                    </span>
                    <time dateTime={note.created_at}>{time.format(new Date(note.created_at))}</time>
                  </Link>
                </li>
              ))}
            </ul>
          ) : (
            <p className={styles.empty}>No new notifications or messages in your inbox.</p>
          )}
        </section>
      )}

      {canReadTelephony && (
        <section className={styles.panel} aria-labelledby="role-calls-title" data-tour="work-outcomes">
          <header>
            <div>
              <p className={styles.kicker}>Call activity</p>
              <h3 id="role-calls-title">Recent call outcomes</h3>
            </div>
            <Link href="#telephony/calls">View recent calls <ArrowUpRight size={15} /></Link>
          </header>
          {recentCallsList.length ? (
            <ul className={styles.calls}>
              {recentCallsList.map((call) => (
                <li key={call.id}>
                  <Link href={`#telephony/call/${encodeURIComponent(call.id)}`}>
                    <PhoneCall size={17} aria-hidden="true" />
                    <span>
                      <strong>{call.lead_title || call.destination_masked || "Customer call"}</strong>
                      <small>
                        {call.outcome?.replaceAll("_", " ") || "Ended"}
                        {call.duration_seconds !== null ? ` · ${call.duration_seconds}s` : ""}
                        {call.disposition_status === "pending" ? " · Outcome needed" : ""}
                      </small>
                    </span>
                    <time dateTime={call.ended_at}>{time.format(new Date(call.ended_at))}</time>
                  </Link>
                </li>
              ))}
            </ul>
          ) : (
            <p className={styles.empty}>
              {role === "employee" ? "Completed calls and recorded outcomes will appear here once you place or answer calls." : "Completed calls will appear here."}
            </p>
          )}
        </section>
      )}
    </div>
  );
}
