"use client";

import { ArrowUpRight, CalendarDays, Contact, Layers3, Plus, Users } from "lucide-react";
import { LayoutGroup, animate, motion, useMotionValue, useReducedMotion, useTransform } from "motion/react";
import { useEffect, useId, useState, type KeyboardEvent, type ReactNode } from "react";
import { onSnapshot } from "firebase/firestore";
import { api, ApiError, type EmployeeSession, type WorkspaceDashboard } from "../../lib/api";
import { firebaseAuth, onboardingDocument, priorities, type WorkspacePriority } from "../../lib/firebase";
import { roleLabels } from "../../lib/workspace-labels";
import { DashboardLink, easeOut } from "./workspace-dashboard";
import RoleOperations from "./role-operations";
import OnboardingTracker from "./onboarding-tracker";
import Link from "../app-link";
import styles from "./workspace-dashboard.module.css";

const views = [
  { id: "summary", label: "Overview" },
  { id: "enquiries", label: "Enquiry activity" },
  { id: "people", label: "Workforce" },
] as const;
type View = typeof views[number]["id"];
const number = new Intl.NumberFormat();
const dayLabel = new Intl.DateTimeFormat(undefined, { weekday: "short", timeZone: "UTC" });
const dateLabel = new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric", timeZone: "UTC" });
const dayNumber = new Intl.DateTimeFormat(undefined, { day: "numeric", timeZone: "UTC" });

export default function WorkspaceOverview({ session, revision, onSessionExpired }: {
  session: EmployeeSession;
  revision: object | null;
  onSessionExpired: () => void;
}) {
  const [selectedView, setView] = useState<View>();
  const [guideClosed, setGuideClosed] = useState(() => guideWasClosed(session.firebase_uid));
  const [priority, setPriority] = useState<WorkspacePriority>("summary");
  const [data, setData] = useState<WorkspaceDashboard | null>(null);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const id = useId();
  const reduced = useReducedMotion();
  const view = selectedView ?? priority;

  useEffect(() => {
    const uid = session.firebase_uid;
    if (!uid || session.role !== "super_admin") return;
    let active = true;
    let unsubscribe: (() => void) | undefined;
    const auth = firebaseAuth();
    void auth.authStateReady().then(() => {
      if (!active || auth.currentUser?.uid !== uid) return;
      unsubscribe = onSnapshot(onboardingDocument(uid), (snapshot) => {
        const desired = priorities.find(({ id }) => id === snapshot.data()?.priority);
        if (desired) setPriority(desired.id);
      }, () => { /* General Overview remains usable if preferences cannot be loaded. */ });
    });
    return () => { active = false; unsubscribe?.(); };
  }, [session.firebase_uid, session.role]);

  useEffect(() => {
    const request = new AbortController();
    void api.dashboard(request.signal).then((value) => {
      if (!request.signal.aborted) { setData(value); setFailed(false); }
    }).catch((cause) => {
      if (request.signal.aborted) return;
      if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
      else setFailed(true);
    });
    return () => request.abort();
  }, [session, revision, attempt, onSessionExpired]);

  function navigateTabs(event: KeyboardEvent<HTMLDivElement>) {
    const index = views.findIndex(({ id }) => id === view);
    const next = nextIndex(event.key, index, views.length);
    if (next === undefined) return;
    event.preventDefault();
    setView(views[next].id);
    event.currentTarget.querySelectorAll("button")[next]?.focus();
  }

  const hasBranch = !!data?.structure?.branches;
  const hasTeam = !!data?.structure?.teams;
  const hasTeammate = !!data && (data.people.active > 1 || data.people.invited > 0);
  const newEnquiry = { href: "#customers/new", label: data?.enquiries.total ? "New enquiry" : "Create your first enquiry" };
  const primary = !hasBranch && data?.structure && session.permissions.includes("branches.manage")
    ? { href: "/organization", label: "Create a branch" }
    : priority === "people" && session.permissions.includes("workforce.manage")
      ? (hasTeam ? { href: "/organization#workforce", label: "Invite a teammate" } : { href: "/organization", label: "Create your first team" })
      : newEnquiry;

  function closeGuide() {
    setGuideClosed(true);
    if (session.firebase_uid) window.localStorage.setItem(dismissedKey(session.firebase_uid), "1");
  }

  if (session.role !== "super_admin") {
    return <div className={styles.overview}>
      {failed && <div role="alert" className={styles.loadNotice}><p>Dashboard figures are temporarily unavailable.</p><button type="button" onClick={() => { setFailed(false); setAttempt((current) => current + 1); }}>Retry</button></div>}
      {!data && !failed && <div className={styles.loadNotice} role="status">Loading your workspace…</div>}
      {data && !failed && <RoleOperations session={session} data={data} />}
    </div>;
  }

  return (
    <div className={styles.overview}>
      {data && !failed && <RoleOperations session={session} data={data} />}
      {data?.structure && !failed && !guideClosed && session.role === "super_admin" && session.firebase_uid && <OnboardingTracker
          onClose={closeGuide}
          preferred={priority === "people" ? (hasTeam ? "invite" : "team") : priority === "enquiries" ? "enquiry" : undefined}
          steps={[
            { id: "workspace", title: "Create your workspace", done: hasBranch, description: "Set your workspace name, business time zone and first branch.",
              href: "/organization", action: "Create a branch" },
            { id: "team", title: "Create a team", done: hasTeam, description: "Group staff in a team within your branch.",
              href: "/organization", action: "Open organization structure" },
            { id: "invite", title: "Invite a teammate", done: hasTeammate, description: hasTeam ? "Send someone an invitation to join your workspace."
              : "Create a team before inviting staff to it.", href: hasTeam ? "/organization#workforce" : "/organization",
              action: hasTeam ? "Open employee management" : "Create a team" },
            { id: "enquiry", title: "Open your first enquiry", done: data.enquiries.total > 0,
              description: "Add a contact and record what they want your team to help with.",
              href: hasBranch ? "#customers/new" : "/organization", action: hasBranch ? "New enquiry" : "Create a branch" },
          ]} />}
      <div className={styles.toolbar} data-tour="dashboard-toolbar">
        <LayoutGroup id={id}>
          <div className={styles.segmented} role="tablist" aria-label="Dashboard views" onKeyDown={navigateTabs}>
            {views.map(({ id: key, label }) => (
              <button key={key} id={`${id}-${key}`} type="button" role="tab" aria-selected={view === key} aria-controls={id + "-panel"}
                tabIndex={view === key ? 0 : -1} onClick={() => setView(key)}>
                {view === key && <motion.span layoutId="view" className={styles.segmentSelection} />}
                <span>{label}</span>
              </button>
            ))}
          </div>
        </LayoutGroup>
        {data && <p className={styles.timezone}><CalendarDays size={15} aria-hidden="true" />{data.timezone.replaceAll("_", " ")}</p>}
        <div className={styles.actions}>
          <Link href="/organization#directory" className={styles.secondaryAction}><Users size={16} aria-hidden="true" />View directory</Link>
          {session.permissions.includes("crm.intake") && <Link href={primary.href} className={styles.primaryAction}><Plus size={16} aria-hidden="true" />{primary.label}</Link>}
        </div>
      </div>
      <div id={id + "-panel"} role="tabpanel" aria-labelledby={`${id}-${view}`} tabIndex={0} className={styles.overviewPanel}>
        {failed && <div role="alert" className={styles.loadNotice}><p>Dashboard figures are temporarily unavailable.</p>
          <button type="button" onClick={() => { setFailed(false); setAttempt((current) => current + 1); }}>Retry</button></div>}
        {!data && !failed && <div className={styles.loadNotice} role="status">Loading dashboard figures…</div>}
        {data && !failed && (
          <motion.div key={view} initial={reduced ? false : "hidden"} animate="shown" variants={{ hidden: {}, shown: { transition: { staggerChildren: reduced ? 0 : 0.045 } } }} className={styles.panels}>
            {view === "summary" && <MetricCards data={data} role={session.role} />}
            <div className={styles.featureGrid} data-view={view} data-tour="dashboard-trends">
              {view !== "enquiries" && <ActiveAccounts people={data.people} />}
              {view !== "people" && <EnquiryChart activity={data.enquiries.activity} />}
              {view === "people" && <RoleMix people={data.people} />}
            </div>
            {view !== "people" && <div className={styles.detailGrid} data-view={view} data-tour="dashboard-details">
              <RecentEnquiries enquiries={data.enquiries.recent} timezone={data.timezone} />
              {view === "summary" && <RoleMix people={data.people} />}
            </div>}
          </motion.div>
        )}
      </div>
    </div>
  );
}

function guideWasClosed(uid: string | null | undefined) {
  if (!uid) return false;
  try { return window.localStorage.getItem(dismissedKey(uid)) === "1"; } catch { return false; }
}

function dismissedKey(uid: string) {
  return `my-connect:getting-started-dismissed:${uid}`;
}

function nextIndex(key: string, index: number, length: number) {
  if (key === "ArrowRight") return (index + 1) % length;
  if (key === "ArrowLeft") return (index + length - 1) % length;
  if (key === "Home") return 0;
  if (key === "End") return length - 1;
}

const panelMotion = {
  hidden: { opacity: 0, y: 12 },
  shown: { opacity: 1, y: 0, transition: { duration: 0.48, ease: easeOut } },
};

function Count({ value }: { value: number }) {
  const reduced = useReducedMotion();
  const count = useMotionValue(reduced ? value : 0);
  const output = useTransform(count, (current) => number.format(Math.round(current)));

  useEffect(() => {
    if (reduced) { count.set(value); return; }
    const animation = animate(count, value, { duration: 0.75, ease: easeOut });
    return () => animation.stop();
  }, [count, value, reduced]);

  return <><span className="visually-hidden">{number.format(value)}</span><motion.span aria-hidden="true">{output}</motion.span></>;
}

const scopeWords: Record<EmployeeSession["role"], { people: string; contacts: string; enquiries: string; structure: string }> = {
  super_admin: { people: "People across workspace", contacts: "Customer contacts", enquiries: "Total enquiries", structure: "Organization structure" },
  branch_admin: { people: "People in branch", contacts: "Contacts in branch", enquiries: "Enquiries in branch", structure: "Teams in branch" },
  team_leader: { people: "People in team", contacts: "Contacts in team", enquiries: "Enquiries in team", structure: "Teams in scope" },
  employee: { people: "Workspace people", contacts: "Customer contacts", enquiries: "Total enquiries", structure: "Teams in scope" },
};

function MetricCards({ data, role }: { data: WorkspaceDashboard; role: EmployeeSession["role"] }) {
  const words = scopeWords[role] ?? scopeWords.super_admin;
  const metrics = [
    { title: words.people, value: data.people.total, detail: `${number.format(data.people.active)} active accounts`, icon: Users, href: "/organization#directory", link: "Browse people" },
    { title: words.contacts, value: data.enquiries.contacts, detail: "With visible enquiries", icon: Contact, href: "#customers", link: "Browse contacts" },
    { title: words.enquiries, value: data.enquiries.total, detail: role === "super_admin" ? "Across your workspace" : "In your assigned scope", icon: Layers3, href: "#customers", link: "Open CRM" },
  ];
  if (data.structure) metrics.push({ title: words.structure, value: data.structure.teams,
    detail: `${number.format(data.structure.branches)} branches · ${number.format(data.structure.departments)} departments`,
    icon: Layers3, href: "/organization", link: "View structure" });

  return <section aria-label="Key figures" className={styles.metrics} data-tour="dashboard-metrics">
    {metrics.map(({ title, value, detail, icon: Icon, href, link }, index) => (
      <motion.article variants={panelMotion} key={title} className={styles.metric} data-tone={index}>
        <div className={styles.metricTop}><h2>{title}</h2><span className={styles.metricIcon}><Icon size={17} aria-hidden="true" /></span></div>
        <p className={styles.metricValue}><Count value={value} /></p>
        <p className={styles.metricDetail}>{detail}</p>
        <DashboardLink href={href}>{link}</DashboardLink>
      </motion.article>
    ))}
  </section>;
}

function ActiveAccounts({ people }: { people: WorkspaceDashboard["people"] }) {
  const id = useId();
  const percent = people.total ? Math.round(100 * people.active / people.total) : 0;
  const angle = percent * Math.PI / 100;
  const needleX = 140 - 106 * Math.cos(angle);
  const needleY = 140 - 106 * Math.sin(angle);
  const reduced = useReducedMotion();

  return <motion.section variants={panelMotion} className={`${styles.panel} ${styles.gaugePanel}`} aria-label="Active accounts">
    <h2>Active accounts</h2>
    <div className={styles.gauge}>
      <svg viewBox="0 0 280 150" aria-hidden="true">
        <defs><linearGradient id={id} x2="1" y2="0"><stop stopColor="#939591" /><stop offset=".55" stopColor="#f8f9f6" /><stop offset="1" stopColor="#a8aca6" /></linearGradient></defs>
        {Array.from({ length: 33 }, (_, index) => (
          <line key={index} x1="140" x2="140" y1={index % 4 === 0 ? 7 : 12} y2="19" transform={`rotate(${index * 5.625 - 90} 140 140)`}
            stroke={index / 32 <= percent / 100 ? "#bcc0ba" : "#50534f"} strokeWidth="2" strokeLinecap="round" />
        ))}
        <path d="M34 140 A106 106 0 0 1 246 140" className={styles.gaugeTrack} />
        {percent > 0 && <motion.path d="M34 140 A106 106 0 0 1 246 140" pathLength={100} stroke={`url(#${id})`}
          className={styles.gaugeProgress} initial={reduced ? false : { strokeDasharray: "0 101" }}
          animate={{ strokeDasharray: `${percent} 101` }} transition={{ duration: reduced ? 0 : 0.9, ease: easeOut }} />}
        {percent > 0 && <motion.circle cx={needleX} cy={needleY} r="6.3" className={styles.gaugeMarker}
          initial={reduced ? false : { opacity: 0 }} animate={{ opacity: 1 }} transition={{ delay: reduced ? 0 : 0.36, duration: reduced ? 0 : 0.25 }} />}
      </svg>
      <div className={styles.gaugeReadout}><strong>{percent}%</strong><span>{number.format(people.active)} of {number.format(people.total)} active</span></div>
    </div>
    <dl className={styles.gaugeStats}>
      <div><dt>Invited</dt><dd>{number.format(people.invited)}</dd></div>
      <div><dt>Offboarded</dt><dd>{number.format(people.offboarded)}</dd></div>
    </dl>
    <DashboardLink href="/organization#directory">View people</DashboardLink>
  </motion.section>;
}

function EnquiryChart({ activity }: { activity: WorkspaceDashboard["enquiries"]["activity"] }) {
  const [range, setRange] = useState(7);
  const [picked, setPicked] = useState("");
  const days = activity.slice(-range);
  const active = days.find(({ date }) => date === picked) ?? days[days.length - 1];
  const total = days.reduce((sum, day) => sum + day.count, 0);
  const step = Math.max(1, Math.ceil(Math.max(...days.map(({ count }) => count)) / 4));
  const reduced = useReducedMotion();

  function changeRange(days: number) {
    setRange(days);
    setPicked("");
  }

  return <motion.section variants={panelMotion} className={`${styles.panel} ${styles.chartPanel}`} aria-label="Enquiries opened">
    <header className={styles.panelHeader}>
      <div><h2>Enquiries opened</h2><p>{number.format(total)} in the last {range} days</p></div>
      <div className={`${styles.segmented} ${styles.smallSegments}`} role="group" aria-label="Enquiry history range">
        <button type="button" aria-pressed={range === 7} onClick={() => changeRange(7)}>7 days</button>
        <button type="button" aria-pressed={range === 14} onClick={() => changeRange(14)}>14 days</button>
      </div>
    </header>
    <div className={styles.chart}>
      <div className={styles.chartGrid} aria-hidden="true">{[4, 3, 2, 1, 0].map((tick) => <div key={tick}><span>{number.format(tick * step)}</span><i /></div>)}</div>
      <div className={styles.chartColumns} role="group" aria-label="Enquiries per day" onKeyDown={(event) => {
        const index = days.findIndex(({ date }) => date === active?.date);
        const next = nextIndex(event.key, index, days.length);
        if (next === undefined) return;
        event.preventDefault();
        event.currentTarget.querySelectorAll("button")[next]?.focus();
      }}>
        {days.map(({ date, count }, index) => {
          const day = new Date(date);
          const label = range === 7 ? dayLabel.format(day) : dayNumber.format(day);
          const accessibleDate = range === 7 ? `${label} ${dateLabel.format(day)}` : dateLabel.format(day);
          return <button key={date} type="button" aria-label={`${accessibleDate}, ${number.format(count)} ${count === 1 ? "enquiry" : "enquiries"}`}
            aria-pressed={date === active?.date} onClick={() => setPicked(date)} onPointerEnter={() => setPicked(date)} onFocus={() => setPicked(date)}>
            <span className={styles.barTrack}>
              <motion.span className={styles.bar} data-empty={count === 0} initial={reduced ? false : { height: 0 }}
                animate={{ height: `${count / (4 * step) * 100}%` }} transition={{ duration: reduced ? 0 : 0.55, delay: reduced ? 0 : index * 0.018, ease: easeOut }} />
            </span>
            <span className={styles.barLabel}>{label}</span>
          </button>;
        })}
      </div>
    </div>
    {active && <p className={styles.chartReadout}><time dateTime={active.date}>{dateLabel.format(new Date(active.date))}</time><strong>{number.format(active.count)} {active.count === 1 ? "enquiry" : "enquiries"}</strong></p>}
  </motion.section>;
}

const roleOrder = ["employee", "team_leader", "branch_admin", "super_admin"] as const;
const sliceColors = ["var(--slice-one)", "var(--slice-two)", "var(--slice-three)", "var(--slice-four)"];

function RoleMix({ people }: { people: WorkspaceDashboard["people"] }) {
  const [selected, setSelected] = useState<string | null>(null);
  const parts = roleOrder.flatMap((role, index) => {
    const entry = people.roles.find((item) => item.role === role);
    return entry ? [{ ...entry, color: sliceColors[index] }] : [];
  });
  const focused = parts.find(({ role }) => role === selected);
  const segments: string[] = [];
  let start = 0;
  for (const { total, color } of parts) {
    const end = start + total / people.total * 100;
    const gap = parts.length > 1 ? Math.min(0.9, (end - start) / 3) : 0;
    segments.push(`${color} ${start}% ${end - gap}%, var(--surface) ${end - gap}% ${end}%`);
    start = end;
  }

  return <motion.section variants={panelMotion} className={styles.panel} aria-label="Roles in scope">
    <h2>Roles in scope</h2>
    <div className={styles.mix}>
      <ul className={styles.mixLegend}>
        {parts.map(({ role, total, color }) => <li key={role}>
          <button type="button" aria-pressed={selected === role} onClick={() => setSelected(selected === role ? null : role)}>
            <i style={{ background: color }} aria-hidden="true" /><span>{roleLabels[role]}</span><strong>{number.format(total)}</strong>
          </button>
        </li>)}
      </ul>
      <div className={styles.donut} style={{ background: segments.length ? `conic-gradient(${segments.join(", ")})` : "var(--well)" }}>
        <div><strong>{focused ? `${Math.round(focused.total / people.total * 100)}%` : number.format(people.total)}</strong>
          <span>{focused ? roleLabels[focused.role] : "People"}</span></div>
      </div>
    </div>
  </motion.section>;
}

function RecentEnquiries({ enquiries, timezone }: { enquiries: WorkspaceDashboard["enquiries"]["recent"]; timezone: string }) {
  const format = new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric", timeZone: timezone });
  let content: ReactNode = <p className={styles.panelEmpty}>No enquiries are visible in your workspace yet.</p>;
  if (enquiries.length) content = <ul className={styles.recentList}>{enquiries.map((enquiry) => (
    <li key={enquiry.id}><a href={"#customers/lead/" + encodeURIComponent(enquiry.id)}>
      <span className={styles.recentIcon}><Contact size={17} aria-hidden="true" /></span>
      <span><strong>{enquiry.title}</strong><small>{enquiry.branch}</small></span>
      <time dateTime={enquiry.created_at}>{format.format(new Date(enquiry.created_at))}</time>
      <ArrowUpRight size={15} aria-hidden="true" />
    </a></li>
  ))}</ul>;

  return <motion.section variants={panelMotion} className={styles.panel} aria-label="Recent enquiries">
    <header className={styles.panelHeader}><h2>Recent enquiries</h2><DashboardLink href="#customers">Browse customers</DashboardLink></header>
    {content}
  </motion.section>;
}
