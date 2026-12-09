"use client";

import { useCallback, useEffect, useEffectEvent, useRef, useState } from "react";
import { api, ApiError, type DirectoryMember, type DirectoryPage, type EmployeeSession, type LoginState } from "../lib/api";
import { roleLabels, workspaceTitles } from "../lib/workspace-labels";
import DataTable, { type Column } from "./data-table";
import { Enrollment, IdentityPanel, message, SignIn } from "./identity-forms";
import Workforce from "./workforce";
import Organization from "./organization";
import { Administrators, Audit } from "./governance";
import Customers from "./customers";
import CatalogSettings from "./catalog-settings";

const columns: Column<DirectoryMember>[] = [
  { key: "name", label: "Name", cell: (row) => row.name },
  { key: "role", label: "Role", cell: (row) => roleLabels[row.role] },
  { key: "branch", label: "Branch", cell: (row) => row.branch ?? "—" },
  { key: "team", label: "Team", cell: (row) => row.team ?? "—" },
  { key: "extension", label: "Extension", cell: (row) => row.extension ?? "—" },
  { key: "status", label: "Status", cell: (row) => row.active ? "Active" : "Offboarded" },
];

export default function LiveWorkspace() {
  const [session, setSession] = useState<EmployeeSession | null>(null);
  const [directory, setDirectory] = useState<DirectoryPage | null>(null);
  const [mode, setMode] = useState<LoginState | "loading" | "signin">("loading");
  const [error, setError] = useState("");
  const [pending, setPending] = useState(false);
  const [section, setSection] = useState("");
  const [change, setChange] = useState<{ employee_id: string } | null>(null);
  const sessionVersion = useRef(0);
  const directoryPage = useEffectEvent(() => directory?.meta.page);

  useEffect(() => {
    const navigate = () => setSection(window.location.hash.slice(1));
    navigate();
    window.addEventListener("hashchange", navigate);
    return () => window.removeEventListener("hashchange", navigate);
  }, []);

  const signedOut = useCallback(() => {
    sessionVersion.current++;
    setSession(null); setDirectory(null); setChange(null); setMode("signin");
  }, []);

  const restore = useCallback(async (isCurrent: () => boolean = () => true) => {
    const version = ++sessionVersion.current;
    try {
      const user = await api.me();
      const people = user.permissions.includes("directory.read") ? await api.directory() : null;
      if (isCurrent() && version === sessionVersion.current) {
        setSession(user);
        setDirectory(people);
        setMode(user.mfa_enrollment_required ? "mfa_enrollment" : "authenticated");
      }
    } catch (cause) {
      if (!isCurrent() || version !== sessionVersion.current) return;
      signedOut();
      if (!(cause instanceof ApiError && [401, 403].includes(cause.status))) setError(message(cause));
    }
  }, [signedOut]);

  useEffect(() => {
    let mounted = true;
    void Promise.resolve().then(() => mounted ? restore(() => mounted) : undefined);
    return () => { mounted = false; };
  }, [restore]);

  useEffect(() => {
    if (mode !== "authenticated") return;
    let open = true;
    const stream = new EventSource("/api/v1/workforce/events");
    stream.addEventListener("access-revoked", () => {
      stream.close();
      signedOut();
    });
    stream.addEventListener("workforce-change", (event) => {
      if (!open) return;
      setChange(JSON.parse(event.data));
      const page = directoryPage();
      void api.directory(page).then((fresh) => { if (open && directoryPage() === page) setDirectory(fresh); }).catch((cause) => {
        if (open && cause instanceof ApiError && cause.status === 401) signedOut();
      });
    });
    stream.onerror = () => {
      if (stream.readyState !== EventSource.CLOSED) return;
      void api.me().catch((cause) => {
        if (open && cause instanceof ApiError && cause.status === 401) signedOut();
      });
    };
    return () => { open = false; stream.close(); };
  }, [mode, signedOut]);

  async function signOut() {
    setPending(true);
    setError("");
    try { await api.signOut(); signedOut(); } catch (cause) { setError(message(cause)); } finally { setPending(false); }
  }

  async function page(number: number) {
    setPending(true);
    try { setDirectory(await api.directory(number)); } catch (cause) {
      if (cause instanceof ApiError && [401, 403].includes(cause.status)) signedOut();
      else setError(message(cause));
    } finally { setPending(false); }
  }

  if (mode === "loading") return <IdentityPanel title="Workspace"><p role="status">Checking your session…</p></IdentityPanel>;
  if (mode === "signin" || mode === "mfa_challenge") return (
    <>
      {error && <p role="alert" className="form-feedback error">{error}</p>}
      <SignIn key={mode} challenge={mode === "mfa_challenge"} onState={async (state) => {
        setError("");
        if (state === "mfa_challenge") setMode(state);
        else await restore();
      }} />
    </>
  );
  if (mode === "mfa_enrollment") return <Enrollment onComplete={restore} onSignOut={signOut} />;
  if (!session) return null;
  const scope = [session.scope.branch_name, session.scope.team_name].filter(Boolean).join(" · ") || session.scope.organization_name;
  const organization = section === "organization" && session.permissions.includes("structure.read");
  const administrators = section === "administrators" && session.permissions.includes("governance.manage");
  const audit = section === "audit" && session.permissions.includes("governance.audit.read");
  const customers = (section === "customers" || section.startsWith("customers/")) && session.permissions.includes("crm.read");
  const catalog = section === "catalog" && session.permissions.includes("crm.intake");
  const overview = !organization && !administrators && !audit && !customers && !catalog;

  return (
    <>
      <a className="skip-link" href="#workspace">Skip to workspace</a>
      <header className="topbar">
        <a className="brand" href="#workspace"><span className="brand-mark" aria-hidden="true"><i /><i /><i /></span>MY CONNECT</a>
        <button type="button" disabled={pending} onClick={() => void signOut()}>Sign out</button>
      </header>
      <div className="shell">
        <aside className="sidebar">
          <nav aria-label="Workspace">
            <a href="#workspace">Overview</a>
            <a href="#directory">Directory</a>
            {session.permissions.includes("crm.read") && <a href="#customers">Customer directory</a>}
            {session.permissions.includes("crm.intake") && <a href="#catalog">CRM settings</a>}
            {session.permissions.includes("structure.read") && <a href="#organization">Organization structure</a>}
            {session.permissions.includes("workforce.manage") && <a href="#workforce">Employee management</a>}
            {session.permissions.includes("governance.manage") && <a href="#administrators">Administrators</a>}
            {session.permissions.includes("governance.audit.read") && <a href="#audit">Privileged audit</a>}
          </nav>
          <section className="sidebar-profile" aria-label="Current employee">
            <div><strong>{session.name}</strong><span>{roleLabels[session.role]}</span></div>
          </section>
        </aside>
        <main id="workspace" tabIndex={-1} className="main">
          <section className="overview" aria-labelledby="workspace-title">
            <div><p className="eyebrow">{roleLabels[session.role]}</p><h1 id="workspace-title">{workspaceTitles[session.role]}</h1><p className="workspace-scope">{scope}</p></div>
          </section>
          {error && <p role="alert" className="error">{error}</p>}
          {overview && <section id="directory" aria-labelledby="directory-title" className="directory">
            <header><h2 id="directory-title">Directory</h2></header>
            <DataTable caption="Workspace directory" columns={columns} rows={directory?.data ?? []} rowKey={(row) => row.employee_id} />
            {directory && (directory.meta.page > 1 || directory.meta.total > directory.meta.per_page) && (
              <nav className="pagination" aria-label="Directory pages">
                <button disabled={pending || directory.meta.page <= 1} onClick={() => void page(directory.meta.page - 1)}>Previous</button>
                <span>Page {directory.meta.page}</span>
                <button disabled={pending || directory.meta.page * directory.meta.per_page >= directory.meta.total} onClick={() => void page(directory.meta.page + 1)}>Next</button>
              </nav>
            )}
          </section>}
          {overview && session.permissions.includes("workforce.manage") && <Workforce onSessionExpired={signedOut} change={change} />}
          {organization && <Organization permissions={session.permissions} onSessionExpired={signedOut} onChanged={() => void restore()} />}
          {administrators && <Administrators onSessionExpired={signedOut} />}
          {audit && <Audit onSessionExpired={signedOut} />}
          {customers && <Customers key={section} path={section} manage={session.permissions.includes("crm.intake")} onSessionExpired={signedOut} />}
          {catalog && <CatalogSettings ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />}
        </main>
      </div>
    </>
  );
}
