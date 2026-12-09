"use client";

import { useCallback, useEffect, useEffectEvent, useRef, useState } from "react";
import { api, ApiError, pagesPreview, type DirectoryMember, type DirectoryPage, type EmployeeSession, type LoginState } from "../lib/api";
import { signOut as signOutFirebase } from "firebase/auth";
import { firebaseAuth } from "../lib/firebase";
import { roleLabels } from "../lib/workspace-labels";
import DataTable, { type Column } from "./data-table";
import { Enrollment, IdentityPanel, message, SignIn } from "./identity-forms";
import LoginPreloader from "./login-preloader";
import Workforce from "./workforce";
import Organization from "./organization";
import { Administrators, Audit } from "./governance";
import Customers from "./customers";
import Imports from "./imports";
import Assignments from "./assignments";
import Privacy from "./privacy";
import Readiness from "./readiness";
import CatalogSettings from "./catalog-settings";
import WorkspaceDashboard, { workspaceSection } from "./ui/workspace-dashboard";
import WorkspaceOverview from "./ui/workspace-overview";
import FirebaseAccess from "./firebase-access";

const columns: Column<DirectoryMember>[] = [
  { key: "name", label: "Name", cell: (row) => row.name },
  { key: "role", label: "Role", cell: (row) => roleLabels[row.role] },
  { key: "branch", label: "Branch", cell: (row) => row.branch ?? "—" },
  { key: "team", label: "Team", cell: (row) => row.team ?? "—" },
  { key: "extension", label: "Extension", cell: (row) => row.extension ?? "—" },
  { key: "status", label: "Status", cell: (row) => row.active ? "Active" : "Offboarded" },
];

export default function LiveWorkspace({ legacy = false }: { legacy?: boolean }) {
  const [status, setStatus] = useState("Checking your session…");
  return (
    <>
      <div inert={!!status}><WorkspaceContent onStatus={setStatus} legacy={legacy} /></div>
      <LoginPreloader status={status} />
    </>
  );
}

function WorkspaceContent({ onStatus, legacy }: { onStatus: (status: string) => void; legacy: boolean }) {
  const [session, setSession] = useState<EmployeeSession | null>(null);
  const [directory, setDirectory] = useState<DirectoryPage | null>(null);
  const [mode, setMode] = useState<LoginState | "loading" | "signin">("loading");
  const [error, setError] = useState("");
  const [pending, setPending] = useState(false);
  const [section, setSection] = useState("");
  const [change, setChange] = useState<{ employee_id: string } | null>(null);
  const [liveUpdates, setLiveUpdates] = useState(true);
  const [resumeFirebase, setResumeFirebase] = useState(true);
  const sessionVersion = useRef(0);
  const firebaseUser = useRef<string | null>(null);
  const directoryPage = useEffectEvent(() => directory?.meta.page);

  useEffect(() => {
    const navigate = () => setSection(window.location.hash.slice(1));
    navigate();
    window.addEventListener("hashchange", navigate);
    return () => window.removeEventListener("hashchange", navigate);
  }, []);

  useEffect(() => { window.scrollTo(0, 0); }, [section]);

  useEffect(() => {
    if (!pagesPreview || mode !== "authenticated" || !["", "workspace", "directory"].includes(section)) return;
    let current = true;
    const version = sessionVersion.current;
    void api.directory().then((result) => {
      if (current && version === sessionVersion.current) setDirectory(result);
    }).catch(() => { /* Preserve the last directory result. */ });
    return () => { current = false; };
  }, [mode, section]);

  const signedOut = useCallback(() => {
    sessionVersion.current++;
    if (firebaseUser.current) {
      setResumeFirebase(false);
      if (firebaseAuth().currentUser?.uid === firebaseUser.current) {
        void signOutFirebase(firebaseAuth()).catch(() => { /* A fresh sign-in is required. */ });
      }
    }
    firebaseUser.current = null;
    setSession(null); setDirectory(null); setChange(null); setMode("signin");
  }, []);

  const restore = useCallback(async (isCurrent: () => boolean = () => true) => {
    const version = ++sessionVersion.current;
    try {
      const user = await api.me();
      const people = user.permissions.includes("directory.read") ? await api.directory() : null;
      if (isCurrent() && version === sessionVersion.current) {
        firebaseUser.current = user.firebase_uid ?? null;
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
    void Promise.resolve().then(async () => {
      if (!mounted) return;
      await restore(() => mounted);
      if (mounted) onStatus("");
    });
    return () => { mounted = false; };
  }, [restore, onStatus]);

  useEffect(() => {
    if (!session?.firebase_uid || !session.firebase_session_expires_at) return;
    const expiresAt = session.firebase_session_expires_at;
    let active = true;
    let timer: ReturnType<typeof setTimeout>;
    async function renew() {
      try {
        const auth = firebaseAuth();
        await auth.authStateReady();
        if (!active) return;
        if (!auth.currentUser || auth.currentUser.uid !== session?.firebase_uid) {
          await api.signOut();
          if (active) signedOut();
          return;
        }
        const token = await auth.currentUser.getIdToken(true);
        if (!active) return;
        if (await api.firebaseSession(token) !== "authenticated") throw new Error("Sign in again to continue.");
        if (active) await restore(() => active);
      } catch (cause) {
        if (!active) return;
        if (Date.now() < expiresAt * 1000 && !(cause instanceof ApiError && [401, 403].includes(cause.status))) {
          timer = setTimeout(() => void renew(), 15000);
        } else {
          signedOut();
        }
      }
    }
    timer = setTimeout(() => void renew(), Math.max(0, expiresAt * 1000 - Date.now() - 90000));
    return () => { active = false; clearTimeout(timer); };
  }, [session, restore, signedOut]);

  useEffect(() => {
    let active = true;
    void api.capabilities().then((capabilities) => {
      if (active) setLiveUpdates(capabilities.workforce_stream);
    }).catch(() => { /* Keep the stream enabled and let the stream fall back. */ });
    return () => { active = false; };
  }, []);

  useEffect(() => {
    if (pagesPreview || !liveUpdates || mode !== "authenticated") return;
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
  }, [mode, liveUpdates, signedOut]);

  async function signOut() {
    setPending(true);
    setError("");
    try {
      await api.signOut();
      if (!pagesPreview && session?.firebase_uid) await signOutFirebase(firebaseAuth());
      signedOut();
    } catch (cause) { setError(message(cause)); } finally { setPending(false); }
  }

  async function previewAs(id: string) {
    setPending(true);
    setError("");
    try {
      await api.openDemoSession({ employee_id: id });
      window.location.hash = "workspace";
      await restore();
    } catch (cause) { setError(message(cause)); } finally { setPending(false); }
  }

  async function page(number: number) {
    setPending(true);
    try { setDirectory(await api.directory(number)); } catch (cause) {
      if (cause instanceof ApiError && [401, 403].includes(cause.status)) signedOut();
      else setError(message(cause));
    } finally { setPending(false); }
  }

  if (mode === "loading") return null;
  if (pagesPreview && mode === "signin") return <IdentityPanel title="Try the workspace">
    <div className="identity-form">
      <p>Choose a sample role to explore the public demo.</p>
      {error && <p role="alert" className="error">{error}</p>}
      <PreviewRole current="" pending={pending} onSelect={previewAs} />
    </div>
  </IdentityPanel>;
  if (mode === "signin" && !legacy) return <FirebaseAccess mode="signin" resumeExisting={resumeFirebase} />;
  if (mode === "signin" || mode === "mfa_challenge") return (
    <>
      {error && <p role="alert" className="form-feedback error">{error}</p>}
      <SignIn onStatus={onStatus} key={mode} challenge={mode === "mfa_challenge"} onState={async (state) => {
        setError("");
        if (state === "mfa_challenge") setMode(state);
        else await restore();
      }} />
    </>
  );
  if (mode === "mfa_enrollment") return <Enrollment onComplete={restore} onSignOut={signOut} />;
  if (!session) return null;
  const active = workspaceSection(section, session.permissions);

  return (
    <WorkspaceDashboard session={session} active={active} pending={pending} signOut={() => void signOut()}
      preview={pagesPreview && <><p><strong>Public demo</strong> · Sample data. Changes reset when you reload.</p>
        <PreviewRole current={session.employee_id} pending={pending} onSelect={previewAs} /></>}>
      {error && <p role="alert" className="error">{error}</p>}
      {active === "workspace" && session.permissions.includes("crm.read") && (
        <WorkspaceOverview key={session.employee_id} session={session} revision={change} onSessionExpired={signedOut} />
      )}
      {(active === "workspace" || active === "directory") && <section id="directory" aria-labelledby="directory-title" className="directory">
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
      {active === "workforce" && <Workforce onSessionExpired={signedOut} change={change} />}
      {active === "organization" && <Organization permissions={session.permissions} onSessionExpired={signedOut} onChanged={() => void restore()} />}
      {active === "administrators" && <Administrators onSessionExpired={signedOut} />}
      {active === "audit" && <Audit onSessionExpired={signedOut} />}
      {active === "customers" && <Customers key={section} path={section} manage={session.permissions.includes("crm.intake")} onSessionExpired={signedOut} />}
      {active === "catalog" && <CatalogSettings ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />}
      {active === "imports" && <Imports ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />}
      {active === "assignments" && <Assignments ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />}
      {active === "privacy" && <Privacy ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />}
      {active === "readiness" && <Readiness onSessionExpired={signedOut} />}
    </WorkspaceDashboard>
  );
}

function PreviewRole({ current, pending, onSelect }: { current: string; pending: boolean; onSelect: (id: string) => Promise<void> }) {
  return <label>Preview role<select value={current} disabled={pending} onChange={(event) => void onSelect(event.target.value)}>
    {!current && <option value="" disabled>Select a role</option>}
    <option value="anika">Super Admin</option><option value="mira">Branch Admin</option>
    <option value="arjun">Team Leader</option><option value="neha">Employee</option>
  </select></label>;
}
