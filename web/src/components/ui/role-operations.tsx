"use client";

import { ArrowUpRight, CalendarClock, CircleAlert, Contact, PhoneCall, Users } from "lucide-react";
import type { EmployeeSession, WorkspaceDashboard } from "../../lib/api";
import Link from "../app-link";
import styles from "./role-operations.module.css";

const copy = {
  super_admin: { eyebrow: "Organization command center", title: "Every branch, one clear view", description: "See work waiting for an owner, live calls, follow-ups and outcomes across the organization.", scope: "organization" },
  branch_admin: { eyebrow: "Branch command center", title: "Keep your branch moving", description: "Track branch work, help teams clear callbacks and review call outcomes.", scope: "branch" },
  team_leader: { eyebrow: "Team command center", title: "Guide your team today", description: "See team assignments, follow-ups and calls that need attention.", scope: "team" },
  employee: { eyebrow: "My work today", title: "Your next conversation starts here", description: "Your assigned enquiries, callbacks and recent calls are ready in one place.", scope: "own" },
} as const;

export default function RoleOperations({ session, data }: { session: EmployeeSession; data: WorkspaceDashboard }) {
  const role = session.role;
  const content = copy[role];
  const operations = data.operations;
  const canReadTelephony = session.permissions.includes("telephony.read");
  const firstName = session.name.trim().split(/\s+/)[0] || session.name;
  const metrics = role === "employee" ? [
    { label: "My enquiries", value: operations.leads_in_scope, icon: Contact, href: "#customers", detail: "Assigned to you" },
    { label: "Due today", value: operations.tasks_due_today, icon: CalendarClock, href: "#telephony", detail: "Callbacks and follow-ups" },
    { label: "Overdue", value: operations.overdue_tasks, icon: CircleAlert, href: "#telephony", detail: "Needs your attention" },
    { label: "Calls awaiting outcome", value: operations.pending_dispositions, icon: PhoneCall, href: "#telephony", detail: "Complete the call record" },
  ] : role === "team_leader" ? [
    { label: "Team enquiries", value: operations.leads_in_scope, icon: Contact, href: "#customers", detail: "Across your team" },
    { label: "Unassigned", value: operations.unassigned_leads, icon: Users, href: "#assignments", detail: "Ready to distribute" },
    { label: "Overdue callbacks", value: operations.overdue_tasks, icon: CalendarClock, href: "#telephony", detail: "Team follow-ups" },
    { label: "Outcomes pending", value: operations.pending_dispositions, icon: PhoneCall, href: "#telephony", detail: "Team calls to review" },
  ] : [
    { label: role === "branch_admin" ? "Branch enquiries" : "All enquiries", value: operations.leads_in_scope, icon: Contact, href: "#customers", detail: "Visible in your scope" },
    { label: "Unassigned", value: operations.unassigned_leads, icon: Users, href: "#assignments", detail: "Waiting for an owner" },
    { label: "Due today", value: operations.tasks_due_today, icon: CalendarClock, href: "#telephony", detail: "Upcoming callbacks" },
    { label: "Live calls", value: operations.active_calls, icon: PhoneCall, href: "#telephony", detail: "In progress" },
    { label: "Overdue", value: operations.overdue_tasks, icon: CircleAlert, href: "#telephony", detail: "Needs attention" },
    { label: "Outcomes pending", value: operations.pending_dispositions, icon: PhoneCall, href: "#telephony", detail: "Unresolved call records" },
  ];

  const time = new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric", hour: "numeric", minute: "2-digit", timeZone: data.timezone });
  return <div className={styles.root} data-role={role}>
    <section className={styles.hero} aria-labelledby="role-dashboard-title" data-tour="work-hero">
      <div><p className={styles.eyebrow}>{content.eyebrow}</p><h2 id="role-dashboard-title">{role === "employee" ? `Good to see you, ${firstName}.` : content.title}</h2><p>{content.description}</p></div>
      <span className={styles.scope}>{content.scope === "own" ? "Your work" : content.scope === "team" ? session.scope.team_name : content.scope === "branch" ? session.scope.branch_name : session.scope.organization_name}</span>
    </section>
    <section className={styles.metrics} aria-label={`${content.scope} work metrics`} data-tour="work-metrics">
      {metrics.filter((metric) => canReadTelephony || metric.href !== "#telephony").map(({ label, value, icon: Icon, href, detail }) => <Link key={label} href={href} className={styles.metric}>
        <span className={styles.metricTop}><span>{label}</span><Icon size={18} aria-hidden="true" /></span>
        <strong>{value.toLocaleString()}</strong><small>{detail}</small>
      </Link>)}
    </section>
    <div className={styles.columns} data-calling={canReadTelephony}>
      {canReadTelephony && <section className={styles.panel} aria-labelledby="role-tasks-title" data-tour="work-tasks">
        <header><div><p className={styles.kicker}>Priority queue</p><h3 id="role-tasks-title">{role === "employee" ? "My next callbacks" : "Callbacks and follow-ups"}</h3></div><Link href="#telephony">Open calling workspace <ArrowUpRight size={15} /></Link></header>
        {operations.tasks.length ? <ul>{operations.tasks.map(task => <li key={task.id}><Link href={`#telephony/task/${encodeURIComponent(task.id)}`}><span><strong>{task.title}</strong><small>{task.kind === "missed_call_callback" ? "Missed call callback" : "Follow-up"} · {task.status}</small></span><time dateTime={task.due_at}>{time.format(new Date(task.due_at))}</time></Link></li>)}</ul> : <p className={styles.empty}>{role === "employee" ? "No callbacks are assigned to you. Your next task will appear here." : "No open callbacks in this scope."}</p>}
      </section>}
      <section className={styles.panel} aria-labelledby="role-leads-title" data-tour="work-leads">
        <header><div><p className={styles.kicker}>Customer work</p><h3 id="role-leads-title">{role === "employee" ? "My enquiries" : role === "team_leader" ? "Team enquiries" : "Recent enquiries"}</h3></div><Link href="#customers">Open directory <ArrowUpRight size={15} /></Link></header>
        {operations.leads.length ? <ul>{operations.leads.map(lead => <li key={lead.id}><Link href={`#customers/lead/${encodeURIComponent(lead.id)}`}><span><strong>{lead.title}</strong><small>{role === "employee" ? lead.branch : `${lead.branch} · ${lead.owner_name || "Unassigned"}`}</small></span><time dateTime={lead.created_at}>{time.format(new Date(lead.created_at))}</time></Link></li>)}</ul> : <p className={styles.empty}>{role === "employee" ? "No enquiries are assigned to you yet." : "No enquiries are visible in this scope yet."}</p>}
      </section>
    </div>
    {canReadTelephony && <section className={styles.panel} aria-labelledby="role-calls-title" data-tour="work-outcomes">
      <header><div><p className={styles.kicker}>Call activity</p><h3 id="role-calls-title">Recent outcomes</h3></div><Link href="#telephony">View all calls <ArrowUpRight size={15} /></Link></header>
      {operations.recent_calls.length ? <ul className={styles.calls}>{operations.recent_calls.map(call => <li key={call.id}><Link href={`#telephony/call/${encodeURIComponent(call.id)}`}><PhoneCall size={17} aria-hidden="true" /><span><strong>{call.destination_masked || "Customer call"}</strong><small>{call.outcome?.replaceAll("_", " ") || "Ended"}{call.duration_seconds !== null ? ` · ${call.duration_seconds}s` : ""}</small></span><time dateTime={call.ended_at}>{time.format(new Date(call.ended_at))}</time></Link></li>)}</ul> : <p className={styles.empty}>Completed calls will appear here.</p>}
    </section>}
  </div>;
}
