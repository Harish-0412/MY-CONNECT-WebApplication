"use client";

import "@fontsource-variable/urbanist";
import { ArrowUpRight, Activity, BookOpen, Building2, CircleHelp, Contact, FileUp, LayoutGrid, ListChecks, Lock, LogOut, Menu, Moon, Settings2, ShieldCheck, Sun, Users, X, type LucideIcon } from "lucide-react";
import { LayoutGroup, MotionConfig, motion } from "motion/react";
import Link from "../app-link";
import { useRef, useState, type ReactNode } from "react";
import type { EmployeeSession } from "../../lib/api";
import { roleLabels, workspaceTitles } from "../../lib/workspace-labels";
import ProjectLogo from "../project-logo";
import styles from "./workspace-dashboard.module.css";

export const easeOut: [number, number, number, number] = [0.16, 1, 0.3, 1];

type WorkspaceSection = "workspace" | "directory" | "customers" | "imports" | "assignments" | "privacy" | "readiness" | "organization" | "workforce" | "administrators" | "audit" | "catalog";

const navigation: { id: WorkspaceSection; label: string; icon: LucideIcon; permission?: EmployeeSession["permissions"][number] }[] = [
  { id: "workspace", label: "Overview", icon: LayoutGrid },
  { id: "directory", label: "Directory", icon: Users },
  { id: "customers", label: "Customer directory", icon: Contact, permission: "crm.read" },
  { id: "imports", label: "Spreadsheet import", icon: FileUp, permission: "crm.import" },
  { id: "assignments", label: "Assignment queue", icon: ListChecks, permission: "crm.assign" },
  { id: "privacy", label: "Privacy requests", icon: Lock, permission: "privacy.read" },
  { id: "organization", label: "Organization structure", icon: Building2, permission: "structure.read" },
  { id: "workforce", label: "Employee management", icon: Users, permission: "workforce.manage" },
  { id: "administrators", label: "Administrators", icon: ShieldCheck, permission: "governance.manage" },
  { id: "audit", label: "Privileged audit", icon: BookOpen, permission: "governance.audit.read" },
  { id: "catalog", label: "CRM settings", icon: Settings2, permission: "crm.intake" },
  { id: "readiness", label: "Staging readiness", icon: Activity, permission: "governance.manage" },
];

const themeKey = "my-connect-workspace-theme";

function visibleNavigation(permissions: EmployeeSession["permissions"]) {
  return navigation.filter(({ permission }) => !permission || permissions.includes(permission));
}

export function workspaceSection(hash: string, permissions: EmployeeSession["permissions"]): WorkspaceSection {
  const section = hash.startsWith("customers/") ? "customers" : hash;
  return visibleNavigation(permissions).find(({ id }) => id === section)?.id ?? "workspace";
}

export default function WorkspaceDashboard({ session, active, pending, signOut, preview, children }: {
  session: EmployeeSession;
  active: WorkspaceSection;
  pending: boolean;
  signOut: () => void;
  preview?: ReactNode;
  children: ReactNode;
}) {
  const [dark, setDark] = useState(() => {
    try { return localStorage.getItem(themeKey) === "dark"; } catch { return false; }
  });
  const drawer = useRef<HTMLDialogElement>(null);
  const links = visibleNavigation(session.permissions);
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
        <header className={styles.header}>
          <a className={styles.brand} href="#workspace">
            <span className={styles.brandMark} aria-hidden="true"><ProjectLogo width={32} /></span>
            <span><strong>MY CONNECT</strong>{session.scope.organization_name.toUpperCase() !== "MY CONNECT" && <small>{session.scope.organization_name}</small>}</span>
          </a>
          <LayoutGroup id="workspace-navigation">
            <nav aria-label="Workspace" className={styles.navigation}>
              {links.map(({ id, label }) => (
                <a key={id} href={"#" + id} aria-current={active === id ? "page" : undefined}>
                  {active === id && <motion.span layoutId="current" className={styles.navSelection} />}
                  <span>{label}</span>
                </a>
              ))}
            </nav>
          </LayoutGroup>
          <div className={styles.account}>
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
          <a href="#workspace" aria-label="Workspace home" title="Workspace home" data-active={active === "workspace"}><LayoutGrid size={18} /></a>
          <a href="#directory" aria-label="People shortcut" title="People shortcut" data-active={active === "directory" || active === "workforce"}><Users size={18} /></a>
          {session.permissions.includes("crm.read") && <a href="#customers" aria-label="Browse enquiries" title="Browse enquiries" data-active={active === "customers"}><Contact size={18} /></a>}
          <button className={styles.menuButton} type="button" onClick={() => drawer.current?.showModal()} aria-haspopup="dialog" aria-label="Workspace sections"><Menu size={18} /></button>
          <Link href="/welcome#access" aria-label="Account help" title="Account help"><CircleHelp size={18} /></Link>
          <button type="button" onClick={toggleTheme} aria-label={dark ? "Switch to light theme" : "Switch to dark theme"} title={dark ? "Switch to light theme" : "Switch to dark theme"}>
            {dark ? <Sun size={18} /> : <Moon size={18} />}
          </button>
        </nav>

        <dialog className={styles.drawer} ref={drawer} aria-labelledby="workspace-sections-title">
          <div className={styles.drawerHeading}>
            <h2 id="workspace-sections-title">Workspace sections</h2>
            <button type="button" aria-label="Close menu" onClick={() => drawer.current?.close()}><X size={18} /></button>
          </div>
          <nav aria-label="All workspace sections">
            {links.map(({ id, label, icon: Icon }) => <a key={id} href={"#" + id} onClick={() => drawer.current?.close()} aria-current={active === id ? "page" : undefined}>
              <Icon size={18} aria-hidden="true" />{label}
            </a>)}
          </nav>
        </dialog>

        <main id="workspace" tabIndex={-1} className={styles.main}>
          <div className={styles.heading}>
            <h1>{workspaceTitles[session.role]}</h1>
            <p className={styles.scope}><span aria-hidden="true" />{scope}</p>
          </div>
          {children}
        </main>
      </div>
    </MotionConfig>
  );
}

export function DashboardLink({ href, children }: { href: string; children: ReactNode }) {
  return <a href={href} className={styles.panelLink}>{children}<ArrowUpRight size={14} aria-hidden="true" /></a>;
}
