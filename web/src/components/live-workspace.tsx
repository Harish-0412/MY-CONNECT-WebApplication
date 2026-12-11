"use client";

import { useCallback, useEffect, useEffectEvent, useRef, useState } from "react";
import { api, ApiError, pagesPreview, type AvailabilityMember, type DirectoryPage, type EmployeeSession, type LoginState } from "../lib/api";
import { signOut as signOutFirebase } from "firebase/auth";
import { firebaseAuth, listenForegroundFcm, requestFcmToken } from "../lib/firebase";
import { Enrollment, IdentityPanel, message, SignIn } from "./identity-forms";
import LoginPreloader from "./login-preloader";
import Workforce, { type WorkforceHandle } from "./workforce";
import Organization, { MemberDirectory } from "./organization";
import { Administrators, Audit } from "./governance";
import Customers from "./customers";
import Imports from "./imports";
import Assignments from "./assignments";
import Privacy from "./privacy";
import Readiness from "./readiness";
import Communications from "./communications";
import CatalogSettings from "./catalog-settings";
import TelephonyWorkspace from "./telephony";
import WorkspaceDashboard, { isCallingSection, workspaceSection } from "./ui/workspace-dashboard";
import dashboardStyles from "./ui/workspace-dashboard.module.css";
import WorkspaceOverview from "./ui/workspace-overview";
import RoleReports from "./ui/role-reports";
import FirebaseAccess from "./firebase-access";
import { roleHomeHash } from "../lib/workspace-labels";

export default function LiveWorkspace({ legacy = false, organizationPage = false, signInPage = false }: { legacy?: boolean; organizationPage?: boolean; signInPage?: boolean }) {
  const [status, setStatus] = useState("Checking your session…");
  return (
    <>
      <div inert={!!status}><WorkspaceContent onStatus={setStatus} legacy={legacy} organizationPage={organizationPage} signInPage={signInPage} /></div>
      <LoginPreloader status={status} />
    </>
  );
}

function WorkspaceContent({ onStatus, legacy, organizationPage, signInPage }: { onStatus: (status: string) => void; legacy: boolean; organizationPage: boolean; signInPage: boolean }) {
  const [session, setSession] = useState<EmployeeSession | null>(null);
  const [directory, setDirectory] = useState<DirectoryPage | null>(null);
  const [mode, setMode] = useState<LoginState | "loading" | "signin">("loading");
  const [error, setError] = useState("");
  const [pending, setPending] = useState(false);
  const [section, setSection] = useState("");
  const [change, setChange] = useState<{ employee_id: string } | null>(null);
  const [structureRevision, setStructureRevision] = useState(0);
  const [liveUpdates, setLiveUpdates] = useState(true);
  const [resumeFirebase, setResumeFirebase] = useState(true);
  const [unreadCount, setUnreadCount] = useState(0);
  const [inboxSignal, setInboxSignal] = useState(0);
  const [availability, setAvailability] = useState<AvailabilityMember | null>(null);
  const [availabilityPending, setAvailabilityPending] = useState(false);
  const [availabilitySignal, setAvailabilitySignal] = useState(0);
  const [liveToast, setLiveToast] = useState<{ title: string; body: string; actionUrl: string } | null>(null);
  const sessionVersion = useRef(0);
  const firebaseUser = useRef<string | null>(null);
  const workforceRef = useRef<WorkforceHandle>(null);
  const directoryPage = useEffectEvent(() => directory?.meta.page);

  useEffect(() => {
    const navigate = () => setSection(window.location.hash.slice(1));
    navigate();
    window.addEventListener("hashchange", navigate);
    window.addEventListener("popstate", navigate);
    return () => {
      window.removeEventListener("hashchange", navigate);
      window.removeEventListener("popstate", navigate);
    };
  }, []);

  useEffect(() => {
    if (mode !== "authenticated" || !session) return;
    if ((organizationPage || section === "directory") && (section === "workforce" || section === "directory")) {
      document.getElementById(section)?.scrollIntoView();
    } else {
      window.scrollTo(0, 0);
    }
  }, [organizationPage, section, mode, session]);

  useEffect(() => {
    if (!pagesPreview || mode !== "authenticated" || (!organizationPage && !["", "workspace", "directory"].includes(section))) return;
    let current = true;
    const version = sessionVersion.current;
    void api.directory().then((result) => {
      if (current && version === sessionVersion.current) setDirectory(result);
    }).catch(() => { /* Preserve the last directory result. */ });
    return () => { current = false; };
  }, [mode, section, organizationPage]);

  const signedOut = useCallback(() => {
    sessionVersion.current++;
    if (firebaseUser.current) {
      setResumeFirebase(false);
      if (firebaseAuth().currentUser?.uid === firebaseUser.current) {
        void signOutFirebase(firebaseAuth()).catch(() => { /* A fresh sign-in is required. */ });
      }
    }
    firebaseUser.current = null;
    setSession(null); setDirectory(null); setChange(null);
    if (!pagesPreview && !legacy && !signInPage && !organizationPage) {
      window.location.replace("/welcome");
      return;
    }
    setMode("signin");
  }, [legacy, signInPage, organizationPage]);

  const restore = useCallback(async (isCurrent: () => boolean = () => true) => {
    const version = ++sessionVersion.current;
    setError("");
    try {
      const user = await api.me();
      if (signInPage && !pagesPreview && !user.mfa_enrollment_required) {
        window.location.replace("/");
        return;
      }
      const homeHash = window.location.hash.slice(1);
      if (!organizationPage && !signInPage && !user.mfa_enrollment_required
        && (!homeHash || homeHash === "workspace" || (homeHash.startsWith("workspace/") && homeHash !== roleHomeHash[user.role]))) {
        window.location.hash = roleHomeHash[user.role];
      }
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
  }, [signedOut, signInPage, organizationPage]);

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
    if (mode !== "authenticated") return;
    let active = true;
    void api.capabilities().then((capabilities) => {
      if (active) setLiveUpdates(capabilities.workforce_stream);
    }).catch(() => { /* Keep the stream enabled and let the stream fall back. */ });
    return () => { active = false; };
  }, [mode]);

  const refreshUnread = useCallback(() => {
    if (pagesPreview) return;
    void api.notificationUnreadCount().then((result) => {
      setUnreadCount(result.unread_count);
    }).catch(() => { /* Keep previous unread count. */ });
  }, []);

  const refreshAvailability = useCallback(() => {
    if (pagesPreview || mode !== "authenticated" || !session?.permissions.includes("telephony.read")) return;
    void api.telephonyAvailability()
      .then((overview) => setAvailability(overview.my_availability))
      .catch(() => { /* Keep previous availability. */ });
  }, [mode, session]);

  const changeAvailability = useCallback(async (nextStatus: "available" | "wrap_up" | "break" | "offline") => {
    if (pagesPreview || !session?.permissions.includes("telephony.read")) return;
    setAvailabilityPending(true);
    try {
      const updated = await api.updateTelephonyAvailability({ status: nextStatus });
      setAvailability(updated);
      setAvailabilitySignal((value) => value + 1);
    } catch (cause) {
      if (cause instanceof ApiError && [401, 403].includes(cause.status)) signedOut();
      else setError(message(cause));
    } finally {
      setAvailabilityPending(false);
    }
  }, [session, signedOut]);

  useEffect(() => {
    if (pagesPreview || mode !== "authenticated" || !session?.permissions.includes("telephony.read")) return;
    refreshAvailability();
    const timer = window.setInterval(() => {
      if (document.visibilityState === "hidden") return;
      void api.updateTelephonyAvailability({ heartbeat_only: true })
        .then((updated) => setAvailability(updated))
        .catch(() => { /* Retry on next heartbeat interval. */ });
    }, 30000);
    return () => window.clearInterval(timer);
  }, [mode, session, refreshAvailability]);

  useEffect(() => {
    if (pagesPreview || mode !== "authenticated" || !session?.permissions.includes("notification.read")) return;
    refreshUnread();
    let active = true;
    void api.fcmConfig().then(async (cfg) => {
      if (!active || !cfg.enabled || !cfg.vapid_key) return;
      if (typeof window !== "undefined" && "Notification" in window && Notification.permission === "granted") {
        const result = await requestFcmToken(cfg.vapid_key);
        if (active && result.token) {
          await api.registerFcmToken({ token: result.token, platform: "web", device_label: navigator.userAgent.slice(0, 80) });
        }
      }
    }).catch(() => { /* FCM remains optional if browser/VAPID is unconfigured. */ });

    let stopFcm: (() => void) | undefined;
    void listenForegroundFcm((payload) => {
      if (!active) return;
      const title = payload.notification?.title ?? String(payload.data?.title ?? "New notification");
      const body = payload.notification?.body ?? String(payload.data?.body ?? "");
      const actionUrl = String(payload.data?.action_url ?? "/#communications/inbox");
      setLiveToast({ title, body, actionUrl });
      setInboxSignal((value) => value + 1);
      refreshUnread();
    }).then((unsubscribe) => {
      if (active) stopFcm = unsubscribe;
      else unsubscribe();
    }).catch(() => { /* Ignore unsupported foreground FCM. */ });

    const handleSwMessage = (event: MessageEvent) => {
      const data = event.data as { type?: string; url?: string } | null;
      if (data?.type === "my-connect:open-url" && data.url) {
        const hashIndex = data.url.indexOf("#");
        if (hashIndex >= 0) window.location.hash = data.url.slice(hashIndex + 1);
      }
    };
    navigator.serviceWorker?.addEventListener("message", handleSwMessage);

    return () => {
      active = false;
      stopFcm?.();
      navigator.serviceWorker?.removeEventListener("message", handleSwMessage);
    };
  }, [mode, session, refreshUnread]);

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
    stream.addEventListener("notification-received", (event) => {
      if (!open) return;
      const payload = JSON.parse(event.data) as {
        title?: string;
        body?: string;
        sender_name?: string | null;
        action_url?: string | null;
      };
      const heading = payload.sender_name ? `${payload.sender_name}: ${payload.title ?? "New message"}` : (payload.title ?? "New notification");
      setLiveToast({
        title: heading,
        body: payload.body ?? "",
        actionUrl: payload.action_url || "/#communications/inbox",
      });
      setInboxSignal((value) => value + 1);
      refreshUnread();
    });
    stream.onerror = () => {
      if (stream.readyState !== EventSource.CLOSED) return;
      void api.me().catch((cause) => {
        if (open && cause instanceof ApiError && cause.status === 401) signedOut();
      });
    };
    return () => { open = false; stream.close(); };
  }, [mode, liveUpdates, signedOut, refreshUnread]);

  async function signOut() {
    setPending(true);
    setError("");
    try {
      await api.signOut();
      if (!pagesPreview && session?.firebase_uid) await signOutFirebase(firebaseAuth());
      if (!pagesPreview && !legacy) {
        window.location.replace("/signin");
        return;
      }
      signedOut();
    } catch (cause) { setError(message(cause)); } finally { setPending(false); }
  }

  async function previewAs(id: string) {
    setPending(true);
    setError("");
    try {
      await api.openDemoSession({ employee_id: id });
      window.location.hash = roleHomeHash[(await api.me()).role];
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
  if (mode === "signin" && !pagesPreview && !legacy && !signInPage && !organizationPage) return null;
  if (mode === "signin" && !legacy) return <FirebaseAccess mode="signin" resumeExisting={resumeFirebase}
    serviceError={error} onRetry={() => void restore()} />;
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
  const active = organizationPage
    ? (section === "workforce" && session.role === "branch_admin" && session.permissions.includes("workforce.manage") ? "staff" : "organization")
    : workspaceSection(section, session.permissions, session.role);
  const callingActive = isCallingSection(active);
  const callingFocus = active === "callbacks" ? "callbacks" : active === "calls" ? "calls" : "full";
  const callingLeadId = section.startsWith("telephony/lead/") ? section.slice("telephony/lead/".length) : "";
  const callingTaskId = section.startsWith("telephony/task/") ? section.slice("telephony/task/".length) : "";
  const callingCallId = section.startsWith("telephony/call/") ? section.slice("telephony/call/".length) : "";
  const customersPath = section.startsWith("customers") ? section : "customers";
  const showEmployeeDirectoryOnly =
    (organizationPage || section === "directory") &&
    !session.permissions.includes("structure.read") &&
    session.permissions.includes("directory.read");

  return (
    <WorkspaceDashboard session={session} active={active} pending={pending} unreadCount={unreadCount}
      availability={availability} availabilityPending={availabilityPending}
      onAvailabilityChange={(nextStatus) => void changeAvailability(nextStatus)}
      signOut={() => void signOut()}
      preview={pagesPreview && <><p><strong>Public demo</strong> · Sample data. Changes reset when you reload.</p>
        <PreviewRole current={session.employee_id} pending={pending} onSelect={previewAs} /></>}>
      {error && <p role="alert" className="error">{error}</p>}
      {active === "workspace" && !showEmployeeDirectoryOnly && session.permissions.includes("crm.read") && (
        <WorkspaceOverview key={session.employee_id} session={session} revision={change} onSessionExpired={signedOut} />
      )}
      {showEmployeeDirectoryOnly && (
        <MemberDirectory directory={directory} pending={pending} onPage={page} />
      )}
      {(active === "organization" || active === "staff") && !showEmployeeDirectoryOnly && (session.permissions.includes("structure.read")
        ? <div className="organization-onboarding">
          <Organization
            permissions={session.permissions}
            onSessionExpired={signedOut}
            onChanged={() => {
              setStructureRevision((value) => value + 1);
              void restore();
            }}
            directory={directory}
            directoryPending={pending}
            onDirectoryPage={page}
            onManageMember={(employeeId) => workforceRef.current?.openEmployee(employeeId)}
            onInviteToScope={(branchId, teamId) => workforceRef.current?.openInvite(branchId || undefined, teamId || undefined)}
          />
          {session.permissions.includes("workforce.manage") && (
            <Workforce
              ref={workforceRef}
              key={structureRevision}
              onSessionExpired={signedOut}
              change={change}
              onChanged={() => void restore()}
            />
          )}
        </div>
        : <p role="alert">You don’t have access to the organization structure.</p>)}
      {active === "administrators" && <Administrators onSessionExpired={signedOut} />}
      {active === "audit" && <Audit onSessionExpired={signedOut} />}

      {active === "catalog" && <CatalogSettings ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />}
      {active === "privacy" && <Privacy ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />}
      {active === "readiness" && <Readiness onSessionExpired={signedOut} />}
      {active === "reports" && (
        <RoleReports key={`reports-${session.employee_id}`} session={session} revision={change} onSessionExpired={signedOut} />
      )}
      {callingActive && session.permissions.includes("telephony.read") && (
        <div className="calling-page">
          <TelephonyWorkspace key={[callingFocus, callingLeadId, callingTaskId, callingCallId].join(":")} session={session}
            focus={callingFocus} initialLeadId={callingLeadId}
            initialTaskId={callingTaskId} initialCallId={callingCallId}
            availabilitySignal={availabilitySignal}
            onAvailabilityUpdated={(updated) => setAvailability(updated)}
            onSessionExpired={signedOut} />
        </div>
      )}
      {active === "customers" && session.permissions.includes("crm.read") && (
        <div className="calling-page">
          <Customers key={customersPath} path={customersPath} role={session.role} manage={session.permissions.includes("crm.intake")}
            canCall={session.permissions.includes("telephony.call")} onSessionExpired={signedOut} />
        </div>
      )}
      {active === "imports" && session.permissions.includes("crm.import") && (
        <div className="calling-page">
          <Imports ownBranch={session.scope.branch_id} onSessionExpired={signedOut} />
        </div>
      )}
      {active === "assignments" && session.permissions.includes("crm.assign") && (
        <div className="calling-page">
          <Assignments role={session.role} ownBranch={session.scope.branch_id} ownTeam={session.scope.team_id} onSessionExpired={signedOut} />
        </div>
      )}
      {(active === "communications" || active === "schedules") && (
        <Communications section={section} session={session} inboxSignal={inboxSignal}
          onUnreadChanged={refreshUnread} onSessionExpired={signedOut} />
      )}
      {liveToast && (
        <aside className={dashboardStyles.liveToast} role="status" aria-live="polite">
          <strong>{liveToast.title}</strong>
          {liveToast.body && <p>{liveToast.body}</p>}
          <div className={dashboardStyles.liveToastActions}>
            <a href={liveToast.actionUrl.startsWith("/#") ? liveToast.actionUrl.slice(1) : liveToast.actionUrl} onClick={() => setLiveToast(null)}>
              Open inbox
            </a>
            <button type="button" onClick={() => setLiveToast(null)}>Dismiss</button>
          </div>
        </aside>
      )}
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
