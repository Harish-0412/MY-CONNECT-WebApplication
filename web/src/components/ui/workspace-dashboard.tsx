"use client";

import "@fontsource-variable/urbanist";
import { ArrowUpRight, Activity, BookOpen, Building2, CircleHelp, Contact, FileUp, LayoutGrid, ListChecks, Lock, LogOut, Bell, Menu, Moon, PhoneCall, Settings2, ShieldCheck, Sun, X, type LucideIcon } from "lucide-react";
import { LayoutGroup, MotionConfig, motion } from "motion/react";
import { useRouter } from "next/navigation";
import Link from "../app-link";
import { useEffect, useRef, useState, type ReactNode } from "react";
import type { AvailabilityMember, EmployeeSession } from "../../lib/api";
import { roleHomeHash, roleLabels, workspaceTitles } from "../../lib/workspace-labels";
import ProjectLogo from "../project-logo";
import DashboardTour, { completeDashboardTour, getActiveTourStep, shouldShowFirstTimeDashboardTour, startDashboardTour } from "./dashboard-tour";
import styles from "./workspace-dashboard.module.css";

export const easeOut: [number, number, number, number] = [0.16, 1, 0.3, 1];

type WorkspaceSection = "workspace" | "telephony" | "customers" | "imports" | "assignments" | "privacy" | "communications" | "readiness" | "organization" | "administrators" | "audit" | "catalog";

type NavigationItem = {
  id: WorkspaceSection;
  label: string;
  icon: LucideIcon;
  permission?: EmployeeSession["permissions"][number];
  /** Hidden sections live inside another page, so they stay out of the menus. */
  hidden?: boolean;
};

const navigation: NavigationItem[] = [
  { id: "workspace", label: "Overview", icon: LayoutGrid },
  { id: "organization", label: "Organization structure", icon: Building2, permission: "structure.read" },
  { id: "telephony", label: "Calling workspace", icon: PhoneCall, permission: "telephony.read" },
  { id: "customers", label: "Customer directory", icon: Contact, permission: "crm.read", hidden: true },
  { id: "imports", label: "Spreadsheet import", icon: FileUp, permission: "crm.import", hidden: true },
  { id: "assignments", label: "Assignment queue", icon: ListChecks, permission: "crm.assign", hidden: true },
  { id: "privacy", label: "Privacy requests", icon: Lock, permission: "privacy.read" },
  { id: "communications", label: "Inbox & messages", icon: Bell, permission: "notification.read" },
  { id: "administrators", label: "Administrators", icon: ShieldCheck, permission: "governance.manage" },
  { id: "audit", label: "Privileged audit", icon: BookOpen, permission: "governance.audit.read" },
  { id: "catalog", label: "CRM settings", icon: Settings2, permission: "crm.intake" },
  { id: "readiness", label: "Staging readiness", icon: Activity, permission: "governance.manage" },
];

const themeKey = "my-connect-workspace-theme";

// These sections are parts of one Calling workspace page.
const callingSections = ["telephony", "customers", "imports", "assignments"];

export function isCallingSection(id: WorkspaceSection) {
  return callingSections.includes(id);
}

function permittedNavigation(permissions: EmployeeSession["permissions"]) {
  return navigation.filter(({ permission }) => !permission || permissions.includes(permission));
}

function visibleNavigation(permissions: EmployeeSession["permissions"]) {
  return permittedNavigation(permissions).filter(({ hidden }) => !hidden);
}

export function workspaceSection(hash: string, permissions: EmployeeSession["permissions"]): WorkspaceSection {
  const section = hash.startsWith("workspace/") ? "workspace"
    : hash === "directory" || hash.startsWith("directory/") ? "organization"
    : hash.startsWith("customers/") ? "customers"
    : hash.startsWith("telephony/") ? "telephony"
    : hash === "notifications" || hash === "schedules" || hash.startsWith("communications/") ? "communications" : hash;
  return permittedNavigation(permissions).find(({ id }) => id === section)?.id ?? "workspace";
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
  const links = visibleNavigation(session.permissions);
  const primaryLinks = (["workspace", "organization", "telephony"] as const)
    .flatMap((id) => links.filter((item) => item.id === id));
  const moreLinks = links.filter(({ id }) => !primaryLinks.some((item) => item.id === id));
  // The customer directory, spreadsheet import and assignment queue are parts of the Calling workspace page.
  const current = isCallingSection(active) ? "telephony" : active;
  const inMore = moreLinks.some(({ id }) => id === current);
  const hrefFor = (id: WorkspaceSection) => id === "organization" ? "/organization" : id === "workspace" ? "/#" + roleHomeHash[session.role] : "/#" + id;
  const title = active === "organization" ? "Organization workspace" : active === "workspace" ? workspaceTitles[session.role]
    : isCallingSection(active) ? "Calling workspace"
    : links.find(({ id }) => id === active)?.label ?? workspaceTitles[session.role];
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
          <Link className={styles.brand} href="/#workspace">
            <span className={styles.brandMark} aria-hidden="true"><ProjectLogo width={32} /></span>
            <span><strong>MY CONNECT</strong>{session.scope.organization_name.toUpperCase() !== "MY CONNECT" && <small>{session.scope.organization_name}</small>}</span>
          </Link>
          <LayoutGroup id="workspace-navigation">
            <nav aria-label="Workspace" className={styles.navigation}>
              {primaryLinks.map(({ id, label }) => (
                <Link key={id} href={hrefFor(id)} aria-current={current === id ? "page" : undefined}>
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
          {primaryLinks.map(({ id, label, icon: Icon }) => <Link key={id} href={hrefFor(id)} aria-label={label} title={label} data-active={current === id}><Icon size={18} /></Link>)}
          <button className={styles.menuButton} type="button" onClick={() => drawer.current?.showModal()} aria-haspopup="dialog" aria-label="More workspace sections" title="More workspace sections" data-active={inMore}><Menu size={18} /></button>
        </nav>

        <dialog className={styles.drawer} ref={drawer} aria-labelledby="workspace-sections-title">
          <div className={styles.drawerHeading}>
            <h2 id="workspace-sections-title">More workspace sections</h2>
            <button type="button" aria-label="Close menu" onClick={() => drawer.current?.close()}><X size={18} /></button>
          </div>
          <nav aria-label="All workspace sections">
            {moreLinks.map(({ id, label, icon: Icon }) => <Link key={id} href={hrefFor(id)} onClick={() => drawer.current?.close()} aria-current={active === id ? "page" : undefined}>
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
