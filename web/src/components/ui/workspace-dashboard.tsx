"use client";

import "@fontsource-variable/urbanist";
import { ArrowUpRight, Activity, BarChart3, BookOpen, Building2, CalendarClock, CircleHelp, Contact, FileUp, LayoutGrid, ListChecks, Lock, LogOut, Bell, Menu, Moon, PhoneCall, Settings2, ShieldCheck, Sun, Users, X, type LucideIcon } from "lucide-react";
import { LayoutGroup, MotionConfig, motion } from "motion/react";
import { useRouter } from "next/navigation";
import Link from "../app-link";
import { useEffect, useRef, useState, type ReactNode } from "react";
import type { AvailabilityMember, EmployeeSession, Role } from "../../lib/api";
import { roleHomeHash, roleLabels, workspaceTitles } from "../../lib/workspace-labels";
import ProjectLogo from "../project-logo";
import DashboardTour, { completeDashboardTour, getActiveTourStep, shouldShowFirstTimeDashboardTour, startDashboardTour } from "./dashboard-tour";
import styles from "./workspace-dashboard.module.css";

export const easeOut: [number, number, number, number] = [0.16, 1, 0.3, 1];

export type WorkspaceSection =
  | "workspace"
  | "telephony"
  | "callbacks"
  | "calls"
  | "customers"
  | "imports"
  | "assignments"
  | "reports"
  | "privacy"
  | "communications"
  | "schedules"
  | "readiness"
  | "organization"
  | "staff"
  | "administrators"
  | "audit"
  | "catalog";

type NavigationItem = {
  id: WorkspaceSection;
  label: string;
  href: string;
  icon: LucideIcon;
  permission?: EmployeeSession["permissions"][number];
  primary?: boolean;
};

const allNavigableSections: NavigationItem[] = [
  { id: "workspace", label: "Overview", href: "/#workspace", icon: LayoutGrid },
  { id: "organization", label: "Organization structure", href: "/organization", icon: Building2, permission: "structure.read" },
  { id: "staff", label: "Staff", href: "/organization#workforce", icon: Users, permission: "workforce.manage" },
  { id: "telephony", label: "Calling workspace", href: "/#telephony", icon: PhoneCall, permission: "telephony.read" },
  { id: "callbacks", label: "My callbacks", href: "/#telephony/callbacks", icon: CalendarClock, permission: "telephony.read" },
  { id: "calls", label: "Recent calls", href: "/#telephony/calls", icon: PhoneCall, permission: "telephony.read" },
  { id: "customers", label: "Customer directory", href: "/#customers", icon: Contact, permission: "crm.read" },
  { id: "imports", label: "Spreadsheet import", href: "/#imports", icon: FileUp, permission: "crm.import" },
  { id: "assignments", label: "Assignment queue", href: "/#assignments", icon: ListChecks, permission: "crm.assign" },
  { id: "reports", label: "Reports", href: "/#reports", icon: BarChart3, permission: "crm.read" },
  { id: "privacy", label: "Privacy requests", href: "/#privacy", icon: Lock, permission: "privacy.read" },
  { id: "communications", label: "Inbox & messages", href: "/#communications/inbox", icon: Bell, permission: "notification.read" },
  { id: "schedules", label: "Schedules", href: "/#communications/schedules", icon: CalendarClock, permission: "schedule.read" },
  { id: "administrators", label: "Governance", href: "/#administrators", icon: ShieldCheck, permission: "governance.manage" },
  { id: "audit", label: "Audit", href: "/#audit", icon: BookOpen, permission: "governance.audit.read" },
  { id: "catalog", label: "CRM settings", href: "/#catalog", icon: Settings2, permission: "crm.intake" },
  { id: "readiness", label: "Staging readiness", href: "/#readiness", icon: Activity, permission: "governance.manage" },
];

function roleNavigationItems(role: Role): NavigationItem[] {
  const home = "/#" + roleHomeHash[role];
  if (role === "employee") {
    return [
      { id: "workspace", label: "Overview", href: home, icon: LayoutGrid, primary: true },
      { id: "customers", label: "My leads", href: "/#customers", icon: Contact, permission: "crm.read", primary: true },
      { id: "callbacks", label: "My callbacks", href: "/#telephony/callbacks", icon: CalendarClock, permission: "telephony.read", primary: true },
      { id: "calls", label: "Recent calls", href: "/#telephony/calls", icon: PhoneCall, permission: "telephony.read", primary: true },
      { id: "communications", label: "Inbox", href: "/#communications/inbox", icon: Bell, permission: "notification.read", primary: true },
      { id: "telephony", label: "Calling workspace", href: "/#telephony", icon: PhoneCall, permission: "telephony.read" },
      { id: "organization", label: "My profile", href: "/organization#directory", icon: Users, permission: "directory.read" },
      { id: "schedules", label: "Schedules", href: "/#communications/schedules", icon: CalendarClock, permission: "schedule.read" },
    ];
  }
  if (role === "team_leader") {
    return [
      { id: "workspace", label: "Overview", href: home, icon: LayoutGrid, primary: true },
      { id: "assignments", label: "Team queue", href: "/#assignments", icon: ListChecks, permission: "crm.assign", primary: true },
      { id: "telephony", label: "Team calls", href: "/#telephony", icon: PhoneCall, permission: "telephony.read", primary: true },
      { id: "customers", label: "Team leads", href: "/#customers", icon: Contact, permission: "crm.read", primary: true },
      { id: "callbacks", label: "Team callbacks", href: "/#telephony/callbacks", icon: CalendarClock, permission: "telephony.read" },
      { id: "organization", label: "Team structure", href: "/organization", icon: Building2, permission: "structure.read" },
      { id: "communications", label: "Inbox & messages", href: "/#communications/inbox", icon: Bell, permission: "notification.read" },
      { id: "schedules", label: "Schedules", href: "/#communications/schedules", icon: CalendarClock, permission: "schedule.read" },
    ];
  }
  if (role === "branch_admin") {
    return [
      { id: "workspace", label: "Overview", href: home, icon: LayoutGrid, primary: true },
      { id: "staff", label: "Staff", href: "/organization#workforce", icon: Users, permission: "workforce.manage", primary: true },
      { id: "assignments", label: "Assignments", href: "/#assignments", icon: ListChecks, permission: "crm.assign", primary: true },
      { id: "reports", label: "Branch reports", href: "/#reports", icon: BarChart3, permission: "crm.read", primary: true },
      { id: "telephony", label: "Calling workspace", href: "/#telephony", icon: PhoneCall, permission: "telephony.read" },
      { id: "customers", label: "Branch leads", href: "/#customers", icon: Contact, permission: "crm.read" },
      { id: "organization", label: "Branch structure", href: "/organization", icon: Building2, permission: "structure.read" },
      { id: "imports", label: "Spreadsheet import", href: "/#imports", icon: FileUp, permission: "crm.import" },
      { id: "privacy", label: "Privacy requests", href: "/#privacy", icon: Lock, permission: "privacy.read" },
      { id: "catalog", label: "CRM settings", href: "/#catalog", icon: Settings2, permission: "crm.intake" },
      { id: "communications", label: "Inbox & messages", href: "/#communications/inbox", icon: Bell, permission: "notification.read" },
    ];
  }
  return [
    { id: "workspace", label: "Overview", href: home, icon: LayoutGrid, primary: true },
    { id: "organization", label: "Branches", href: "/organization", icon: Building2, permission: "structure.read", primary: true },
    { id: "administrators", label: "Governance", href: "/#administrators", icon: ShieldCheck, permission: "governance.manage", primary: true },
    { id: "audit", label: "Audit", href: "/#audit", icon: BookOpen, permission: "governance.audit.read", primary: true },
    { id: "reports", label: "Organization reporting", href: "/#reports", icon: BarChart3, permission: "crm.read", primary: true },
    { id: "telephony", label: "Calling workspace", href: "/#telephony", icon: PhoneCall, permission: "telephony.read" },
    { id: "staff", label: "Staff", href: "/organization#workforce", icon: Users, permission: "workforce.manage" },
    { id: "assignments", label: "Assignments", href: "/#assignments", icon: ListChecks, permission: "crm.assign" },
    { id: "customers", label: "Customer directory", href: "/#customers", icon: Contact, permission: "crm.read" },
    { id: "imports", label: "Spreadsheet import", href: "/#imports", icon: FileUp, permission: "crm.import" },
    { id: "privacy", label: "Privacy requests", href: "/#privacy", icon: Lock, permission: "privacy.read" },
    { id: "catalog", label: "CRM settings", href: "/#catalog", icon: Settings2, permission: "crm.intake" },
    { id: "communications", label: "Inbox & messages", href: "/#communications/inbox", icon: Bell, permission: "notification.read" },
    { id: "readiness", label: "Staging readiness", href: "/#readiness", icon: Activity, permission: "governance.manage" },
  ];
}

const themeKey = "my-connect-workspace-theme";

const callingSections: WorkspaceSection[] = ["telephony", "callbacks", "calls"];

export function isCallingSection(id: WorkspaceSection) {
  return callingSections.includes(id);
}

function permittedNavigation(permissions: EmployeeSession["permissions"], items: NavigationItem[] = allNavigableSections) {
  return items.filter(({ permission }) => !permission || permissions.includes(permission));
}

export function workspaceSection(hash: string, permissions: EmployeeSession["permissions"], role?: Role): WorkspaceSection {
  const section = hash.startsWith("workspace/") ? "workspace"
    : hash === "directory" || hash.startsWith("directory/") ? "organization"
    : hash === "workforce" ? "staff"
    : hash.startsWith("customers/") ? "customers"
    : hash === "telephony/callbacks" ? "callbacks"
    : hash === "telephony/calls" ? "calls"
    : hash.startsWith("telephony/") ? "telephony"
    : hash === "reports" && (role === "super_admin" || role === "branch_admin") ? "reports"
    : hash === "schedules" || hash === "communications/schedules" ? "schedules"
    : hash === "notifications" || hash.startsWith("communications/") ? "communications" : hash;
  return permittedNavigation(permissions).find(({ id }) => id === section)?.id ?? "workspace";
}

function sectionTitle(active: WorkspaceSection, role: Role, links: NavigationItem[]): string {
  if (active === "workspace") return workspaceTitles[role];
  if (active === "organization") {
    return role === "super_admin" ? "Branches & organization"
      : role === "branch_admin" ? "Branch structure & staff"
        : role === "team_leader" ? "Team structure" : "My profile";
  }
  if (active === "customers") {
    return role === "employee" ? "My leads"
      : role === "team_leader" ? "Team leads"
        : role === "branch_admin" ? "Branch leads" : "Customer directory";
  }
  if (active === "callbacks") return role === "employee" ? "My callbacks" : "Team callbacks";
  if (active === "calls") return "Recent calls";
  if (active === "telephony") return role === "team_leader" ? "Team calls" : "Calling workspace";
  if (active === "assignments") return role === "team_leader" ? "Team queue" : "Assignment queue";
  if (active === "reports") return role === "branch_admin" ? "Branch reports" : "Organization reporting";
  if (active === "staff") return "Staff";
  if (active === "administrators") return "Governance";
  if (active === "audit") return "Audit";
  return links.find(({ id }) => id === active)?.label ?? workspaceTitles[role];
}

export default function WorkspaceDashboard({
  session,
  active,
  pending,
  unreadCount = 0,
  availability,
  availabilityPending = false,
  onAvailabilityChange,
  signOut,
  preview,
  children,
}: {
  session: EmployeeSession;
  active: WorkspaceSection;
  pending: boolean;
  unreadCount?: number;
  availability?: AvailabilityMember | null;
  availabilityPending?: boolean;
  onAvailabilityChange?: (status: "available" | "wrap_up" | "break" | "offline") => void;
  signOut: () => void;
  preview?: ReactNode;
  children: ReactNode;
}) {
  const [dark, setDark] = useState(() => {
    try { return localStorage.getItem(themeKey) === "dark"; } catch { return false; }
  });
  const drawer = useRef<HTMLDialogElement>(null);
  const router = useRouter();
  const [tourStep, setTourStep] = useState<number | null>(null);
  const isPreview = Boolean(preview);
  useEffect(() => {
    let active = true;
    queueMicrotask(() => {
      if (!active) return;
      const activeStep = getActiveTourStep(session);
      if (activeStep !== null) setTourStep(activeStep);
      else if (!isPreview && shouldShowFirstTimeDashboardTour(session)) setTourStep(startDashboardTour(session));
    });
    return () => { active = false; };
  }, [session, isPreview]);
  const links = permittedNavigation(session.permissions, roleNavigationItems(session.role));
  const primaryLinks = links.filter((item) => item.primary);
  const moreLinks = links.filter((item) => !item.primary);
  const current = active;
  const inMore = moreLinks.some(({ id }) => id === current);
  const title = sectionTitle(active, session.role, links);
  const scope = [session.scope.branch_name, session.scope.team_name].filter(Boolean).join(" · ") || session.scope.organization_name;
  const initials = session.name.trim().split(/\s+/).slice(0, 2).map((part) => part.charAt(0).toUpperCase()).join("");

  function toggleTheme() {
    setDark(!dark);
    try { localStorage.setItem(themeKey, dark ? "light" : "dark"); } catch { /* Session-only preference. */ }
  }

  return (
    <MotionConfig reducedMotion="user" transition={{ ease: easeOut, duration: 0.36 }}>
      <div className={styles.dashboard} data-theme={dark ? "dark" : "light"}>
        <a className="skip-link" href="#workspace">Skip to workspace</a>
        {preview && <div className={styles.preview}>{preview}</div>}
        <header className={styles.header} data-tour="dashboard-nav">
          <Link className={styles.brand} href={`/#${roleHomeHash[session.role]}`}>
            <span className={styles.brandMark} aria-hidden="true"><ProjectLogo width={32} /></span>
            <span><strong>MY CONNECT</strong>{session.scope.organization_name.toUpperCase() !== "MY CONNECT" && <small>{session.scope.organization_name}</small>}</span>
          </Link>
          <LayoutGroup id="workspace-navigation">
            <nav aria-label="Workspace" className={styles.navigation}>
              {primaryLinks.map(({ id, label, href }) => (
                <Link key={href} href={href} aria-current={current === id ? "page" : undefined}>
                  {current === id && <motion.span layoutId="current" className={styles.navSelection} />}
                  <span>{label}</span>
                </Link>
              ))}
              <button type="button" className={styles.moreButton} onClick={() => drawer.current?.showModal()} aria-haspopup="dialog" aria-label="More workspace sections" aria-current={inMore ? "page" : undefined}>
                {inMore && <motion.span layoutId="current" className={styles.navSelection} />}
                <span>More</span><Menu size={15} aria-hidden="true" />
              </button>
            </nav>
          </LayoutGroup>
          <div className={styles.account} data-tour="account-tools">
            {availability && onAvailabilityChange && (
              <div
                className={styles.presencePill}
                title={availability.on_call
                  ? "Automatic status while an active call is in progress"
                  : "Your live calling availability"}
              >
                <span className={styles.presenceDot} data-status={availability.status} aria-hidden="true" />
                {availability.on_call ? (
                  <span className={styles.presenceLocked}>On call</span>
                ) : (
                  <select
                    aria-label="Calling availability"
                    className={styles.presenceSelect}
                    value={availability.status === "on_call" ? "available" : availability.status}
                    disabled={availabilityPending}
                    onChange={(event) =>
                      onAvailabilityChange(event.target.value as "available" | "wrap_up" | "break" | "offline")
                    }
                  >
                    <option value="available">Available</option>
                    <option value="wrap_up">Wrap-up</option>
                    <option value="break">Break</option>
                    <option value="offline">Offline</option>
                  </select>
                )}
              </div>
            )}
            {session.permissions.includes("notification.read") && (
              <Link href="/#communications/inbox" className={styles.inboxTrigger} aria-current={active === "communications" ? "page" : undefined} title="Open Inbox & Messages">
                <Bell size={15} aria-hidden="true" />
                <span>Inbox</span>
                {unreadCount > 0 && <span className={styles.unreadBadge} aria-label={`${unreadCount} unread notifications`}>{unreadCount > 99 ? "99+" : unreadCount}</span>}
              </Link>
            )}
            <button type="button" className={styles.tourTrigger} onClick={() => {
              drawer.current?.close();
              setTourStep(startDashboardTour(session));
            }} aria-label="Take a workspace tour" title="Take a workspace tour">
              <CircleHelp size={16} aria-hidden="true" /><span>Tour</span>
            </button>
            <div className={styles.accountIdentity} title={session.name}>
              <span className={styles.avatar} aria-hidden="true">{initials}</span>
              <div><strong>{session.name}</strong><small>{roleLabels[session.role]}</small></div>
            </div>
            <button type="button" onClick={signOut} disabled={pending} aria-label="Sign out" title="Sign out" className={styles.signOut}>
              <LogOut size={16} aria-hidden="true" />
            </button>
          </div>
        </header>

        <nav className={styles.dock} aria-label="Workspace tools">
          {primaryLinks.map(({ id, label, href, icon: Icon }) => <Link key={href} href={href} aria-label={label} title={label} data-active={current === id}><Icon size={18} /></Link>)}
          <button className={styles.menuButton} type="button" onClick={() => drawer.current?.showModal()} aria-haspopup="dialog" aria-label="More workspace sections" title="More workspace sections" data-active={inMore}><Menu size={18} /></button>
        </nav>

        <dialog className={styles.drawer} ref={drawer} aria-labelledby="workspace-sections-title">
          <div className={styles.drawerHeading}>
            <h2 id="workspace-sections-title">More workspace sections</h2>
            <button type="button" aria-label="Close menu" onClick={() => drawer.current?.close()}><X size={18} /></button>
          </div>
          <nav aria-label="All workspace sections">
            {moreLinks.map(({ id, label, href, icon: Icon }) => <Link key={href} href={href} onClick={() => drawer.current?.close()} aria-current={active === id ? "page" : undefined}>
              <Icon size={18} aria-hidden="true" />{label}
              {id === "communications" && unreadCount > 0 && <span className={styles.unreadBadge}>{unreadCount}</span>}
            </Link>)}
            <button type="button" onClick={toggleTheme}>{dark ? <Sun size={18} /> : <Moon size={18} />}{dark ? "Light theme" : "Dark theme"}</button>
          </nav>
        </dialog>

        <main id="workspace" tabIndex={-1} className={styles.main}>
          <div className={styles.heading} data-tour="page-heading">
            <h1>{title}</h1>
            <p className={styles.scope}><span aria-hidden="true" />{scope}</p>
          </div>
          {children}
        </main>
        {tourStep !== null && <DashboardTour session={session} stepIndex={tourStep} onStepChange={setTourStep}
          onFinish={(returnHome) => {
            completeDashboardTour(session);
            setTourStep(null);
            if (returnHome) router.push(`/#${roleHomeHash[session.role]}`);
          }} />}
      </div>
    </MotionConfig>
  );
}

export function DashboardLink({ href, children }: { href: string; children: ReactNode }) {
  return <Link href={href} className={styles.panelLink}>{children}<ArrowUpRight size={14} aria-hidden="true" /></Link>;
}
