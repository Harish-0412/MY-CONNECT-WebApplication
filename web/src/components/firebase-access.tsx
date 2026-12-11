"use client";

import Image from "next/image";
import { useEffect, useEffectEvent, useState, type FormEvent } from "react";
import { FirebaseError } from "firebase/app";
import {
  createUserWithEmailAndPassword, getMultiFactorResolver, multiFactor, sendEmailVerification,
  sendPasswordResetEmail, signInWithEmailAndPassword, signOut, TotpMultiFactorGenerator, updateProfile,
  type MultiFactorError, type MultiFactorResolver, type TotpSecret, type User,
} from "firebase/auth";
import { getDoc, setDoc } from "firebase/firestore";
import { api, pagesPreview, type FirebaseIdentityState } from "../lib/api";
import { firebaseAuth, firebaseMessage, onboardingDocument, priorities, type WorkspaceDraft } from "../lib/firebase";
import AuthSection from "./ui/auth-section";
import OnboardingTracker from "./ui/onboarding-tracker";
import FormField from "./form-field";
import Link from "./app-link";
import styles from "./ui/auth-section.module.css";

type Mode = "signin" | "register" | "invite" | "forgot";
type Stage = "checking" | "credentials" | "verify" | "setup" | "enroll" | "challenge" | "invitation_required" | "existing_account" | "reset_sent";
type Enrolment = { secret: TotpSecret; qr: string };

const browserTimezone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";

export default function FirebaseAccess({ mode, resumeExisting = true, serviceError = "", onRetry }: {
  mode: Mode; resumeExisting?: boolean; serviceError?: string; onRetry?: () => void;
}) {
  const [authView, setAuthView] = useState<"signin" | "register">(mode === "register" ? "register" : "signin");
  const [stage, setStage] = useState<Stage>(mode === "forgot" ? "credentials" : "checking");
  const [email, setEmail] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [inviteSignIn, setInviteSignIn] = useState(false);
  const [inviteToken, setInviteToken] = useState("");
  const [draft, setDraft] = useState<WorkspaceDraft>();
  const [enrolment, setEnrolment] = useState<Enrolment>();
  const [resolver, setResolver] = useState<MultiFactorResolver>();
  const [pending, setPending] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const [errorCode, setErrorCode] = useState("");

  const activeMode: Mode = mode === "signin" || mode === "register" ? authView : mode;
  const newAccount = activeMode === "register" || (activeMode === "invite" && !inviteSignIn);

  async function next(state: FirebaseIdentityState, user: User) {
    if (state === "authenticated") {
      window.location.replace("/");
      return;
    }
    if (state === "firebase_mfa_enrollment") {
      setStage("enroll");
      return;
    }
    if (state === "firebase_mfa_required") {
      await returnToSignIn("Sign in again and enter your authenticator code to continue.");
      return;
    }
    if (state === "invitation_required" || state === "existing_account") {
      setStage(state);
      return;
    }
    const defaults: WorkspaceDraft = {
      name: user.displayName ?? "", organization: "", branch: "Main branch", timezone: browserTimezone(), priority: "summary",
    };
    const record = await getDoc(onboardingDocument(user.uid)).catch(() => null);
    setDraft(record?.exists() ? record.data() as WorkspaceDraft : defaults);
    setStage("setup");
  }

  async function continueWith(user: User, token: string) {
    setEmail(user.email ?? "");
    if (!user.emailVerified) {
      setStage("verify");
      return;
    }
    const idToken = await user.getIdToken(true);
    if (token) {
      await next(await api.acceptFirebaseInvitation(token, idToken), user);
      return;
    }
    await next(await api.firebaseSession(idToken), user);
  }

  const resume = useEffectEvent(continueWith);
  useEffect(() => {
    if (pagesPreview || mode === "forgot") return;
    let active = true;
    const token = mode === "invite" ? new URLSearchParams(window.location.hash.slice(1)).get("token") ?? "" : "";
    const auth = firebaseAuth();
    void auth.authStateReady().then(async () => {
      if (!active) return;
      setInviteToken(token);
      if (mode === "invite" && !/^[a-f0-9]{64}$/.test(token)) {
        setStage("invitation_required");
      } else if (auth.currentUser && resumeExisting) {
        try {
          await auth.currentUser.reload();
          if (active && auth.currentUser) await resume(auth.currentUser, token);
        } catch (cause) {
          const code = (cause as { code?: unknown } | null)?.code;
          if (typeof code === "string" && ["auth/user-not-found", "auth/user-token-expired", "auth/invalid-user-token", "auth/user-disabled"].includes(code)) {
            await signOut(auth).catch(() => null);
            if (active) setStage("credentials");
          } else {
            throw cause;
          }
        }
      } else {
        setStage("credentials");
      }
    }).catch((cause) => {
      if (!active) return;
      setStage("credentials");
      setError(firebaseMessage(cause));
    });
    return () => { active = false; };
  }, [mode, resumeExisting]);

  async function run(action: () => Promise<void>) {
    setPending(true);
    setError("");
    setErrorCode("");
    setNotice("");
    try {
      await action();
    } catch (cause) {
      if (cause instanceof FirebaseError && cause.code === "auth/multi-factor-auth-required") {
        setResolver(getMultiFactorResolver(firebaseAuth(), cause as MultiFactorError));
        setStage("challenge");
      } else {
        const code = (cause as { code?: unknown } | null)?.code;
        setErrorCode(typeof code === "string" ? code : "");
        setError(firebaseMessage(cause));
      }
    } finally {
      setPending(false);
    }
  }

  async function requestVerification(user: User) {
    const path = activeMode === "invite" ? "/activate" : "/register";
    try {
      await sendEmailVerification(user, { url: new URL(path, window.location.origin).href });
    } catch (cause) {
      if (cause instanceof FirebaseError && cause.code === "auth/unauthorized-continue-uri") {
        await sendEmailVerification(user);
      } else {
        throw cause;
      }
    }
    setNotice("Verification email sent. Check your inbox and spam folder.");
  }

  async function returnToSignIn(messageNotice = "") {
    await signOut(firebaseAuth());
    if (mode !== "invite") {
      if (messageNotice) sessionStorage.setItem("my-connect-signin-notice", messageNotice);
      window.location.replace("/signin");
      return;
    }
    setEnrolment(undefined);
    setResolver(undefined);
    setInviteSignIn(true);
    setStage("credentials");
    setNotice(messageNotice);
  }

  useEffect(() => {
    if (mode !== "signin") return;
    const savedNotice = sessionStorage.getItem("my-connect-signin-notice");
    if (savedNotice) {
      sessionStorage.removeItem("my-connect-signin-notice");
      queueMicrotask(() => setNotice(savedNotice));
    }
  }, [mode]);

  function switchAuthView(nextView: "signin" | "register") {
    setAuthView(nextView);
    setError("");
    setErrorCode("");
    setNotice("");
  }

  async function credentials(values: FormData) {
    const address = String(values.get("email")).trim();
    const auth = firebaseAuth();
    setEmail(address);
    if (activeMode === "forgot") {
      try {
        await sendPasswordResetEmail(auth, address, { url: new URL("/signin", window.location.origin).href });
      } catch (cause) {
        if (cause instanceof FirebaseError && cause.code === "auth/unauthorized-continue-uri") {
          await sendPasswordResetEmail(auth, address);
        } else if (!(cause instanceof FirebaseError) || cause.code !== "auth/user-not-found") {
          throw cause;
        }
      }
      setStage("reset_sent");
      return;
    }
    const password = String(values.get("password"));
    if (!newAccount) {
      const { user } = await signInWithEmailAndPassword(auth, address, password);
      await continueWith(user, inviteToken);
      return;
    }
    const { user } = await createUserWithEmailAndPassword(auth, address, password);
    setStage("verify");
    if (activeMode === "register") await updateProfile(user, { displayName: String(values.get("name")).trim() });
    await requestVerification(user);
  }

  async function provision(values: FormData) {
    const user = currentUser();
    const settings: WorkspaceDraft = {
      name: String(values.get("name")).trim(),
      organization: String(values.get("organization")).trim(),
      branch: String(values.get("branch")).trim(),
      timezone: String(values.get("timezone")).trim(),
      priority: (values.get("priority") || "summary") as WorkspaceDraft["priority"],
    };
    if (!settings.name || !settings.organization || !settings.branch || !settings.timezone) {
      throw new Error("Enter a name, workspace, branch, and time zone.");
    }
    try {
      new Intl.DateTimeFormat(undefined, { timeZone: settings.timezone }).format();
    } catch {
      throw new Error("Choose a valid business time zone.");
    }
    await setDoc(onboardingDocument(user.uid), settings).catch(() => null);
    await next(await api.register({
      name: settings.name, organization: settings.organization, branch: settings.branch, timezone: settings.timezone,
      id_token: await user.getIdToken(true),
    }), user);
  }

  async function setupAuthenticator() {
    const user = currentUser();
    const secret = await TotpMultiFactorGenerator.generateSecret(await multiFactor(user).getSession());
    const { toDataURL } = await import("qrcode");
    const qr = await toDataURL(secret.generateQrCodeUrl(user.email ?? "MY CONNECT", "MY CONNECT"), { width: 176, margin: 2 });
    setEnrolment({ secret, qr });
  }

  function submit(action: (form: FormData) => Promise<void>) {
    return (event: FormEvent<HTMLFormElement>) => {
      event.preventDefault();
      const values = new FormData(event.currentTarget);
      void run(() => action(values));
    };
  }

  let title = activeMode === "register" ? "Create your account" : activeMode === "invite" ? "Join your workspace"
    : activeMode === "forgot" ? "Reset your password" : "Sign in";
  if (stage === "setup") title = "Set up your workspace";
  if (stage === "verify") title = "Verify your email";
  if (stage === "enroll") title = "Set up your authenticator";
  if (stage === "challenge") title = "Verify your sign-in";

  if (pagesPreview) return <AuthSection title={title} description="Account access is available on the connected deployment.">
    <Link href="/welcome">Back to MY CONNECT</Link>
  </AuthSection>;
  const ownerSetup = activeMode === "register" || stage === "setup";
  const reachedVerification = ["verify", "setup", "enroll", "challenge"].includes(stage);
  const verified = ["setup", "enroll", "challenge"].includes(stage);

  return (
    <AuthSection title={title} description={stage === "credentials" && activeMode === "register"
      ? "Create a MY CONNECT workspace as its first administrator." : undefined}
      aside={ownerSetup ? <OnboardingTracker steps={[
        { id: "account", title: "Create your account", description: "Add your name, work email, and password.", done: reachedVerification },
        { id: "email", title: "Verify your email", description: "Open the verification link sent to your work email.", done: verified },
        { id: "security", title: "Secure your account", description: "Protect administrator access with an authenticator app.", done: stage === "setup" },
        { id: "workspace", title: "Create your workspace", description: "Choose its name, first branch, and business time zone.", done: false },
      ]} /> : undefined}>
      {ownerSetup && <p className={styles.mobileProgress}>
        {stage === "setup" ? 3 : verified ? 2 : reachedVerification ? 1 : 0} of 4 steps completed
      </p>}
      {stage === "credentials" && (mode === "signin" || mode === "register") && (
        <div className={styles.modeSwitch} role="group" aria-label="Authentication mode">
          <button type="button" aria-pressed={activeMode === "signin"} onClick={() => switchAuthView("signin")}>Sign in</button>
          <button type="button" aria-pressed={activeMode === "register"} onClick={() => switchAuthView("register")}>Create account</button>
        </div>
      )}
      {stage === "checking" && <p role="status">Checking your account…</p>}
      {notice && <p role="status">{notice}</p>}
      {serviceError && <div role="alert" className="error"><p>{serviceError}</p>
        {onRetry && <button type="button" onClick={onRetry}>Retry connection</button>}</div>}
      {error && <p role="alert" className="error">{error}</p>}
      {stage === "credentials" && errorCode === "auth/email-already-in-use" && (
        <button
          type="button"
          className={styles.inlineAction}
          disabled={pending}
          onClick={() => {
            if (activeMode === "invite") setInviteSignIn(true);
            else switchAuthView("signin");
            setError("");
            setErrorCode("");
          }}
        >
          Sign in with {email || "this email"} instead
        </button>
      )}
      {stage === "credentials" && errorCode === "auth/invalid-credential" && activeMode === "signin" && (
        <button
          type="button"
          className={styles.inlineAction}
          disabled={pending}
          onClick={() => switchAuthView("register")}
        >
          New user? Create an account with {email || "this email"}
        </button>
      )}
      {stage === "credentials" && <form className="identity-form" onSubmit={submit(credentials)}>
        {activeMode === "register" && <FormField id="name" label="Your full name">
          <input id="name" name="name" autoComplete="name" required maxLength={150} />
        </FormField>}
        <FormField id="email" label="Work email">
          <input id="email" name="email" type="email" autoComplete="username" value={email} onChange={(event) => setEmail(event.target.value)} required maxLength={254} />
        </FormField>
        {activeMode !== "forgot" && <FormField id="password" label="Password">
          <div className={styles.password}>
            <input id="password" name="password" type={showPassword ? "text" : "password"}
              autoComplete={newAccount ? "new-password" : "current-password"} required minLength={newAccount ? 12 : undefined} />
            <button type="button" onClick={() => setShowPassword(!showPassword)}>{showPassword ? "Hide" : "Show"}</button>
          </div>
          {newAccount && <small>Use at least 12 characters.</small>}
        </FormField>}
        {activeMode === "signin" && <Link href="/forgot-password">Forgot password?</Link>}
        <button type="submit" className="primary" disabled={pending}>
          {pending ? "Please wait…" : activeMode === "forgot" ? "Send reset link" : newAccount ? "Create account" : "Sign in"}
        </button>
        {activeMode === "signin" && <>
          <p className="identity-switch">New to MY CONNECT? <button type="button" className="text-button" onClick={() => switchAuthView("register")}>Create a workspace</button></p>
          <Link href="/?auth=legacy">Sign in with an existing workspace account</Link>
        </>}
        {activeMode === "register" && <>
          <p className="identity-switch">Already have an account? <button type="button" className="text-button" onClick={() => switchAuthView("signin")}>Sign in</button></p>
          <p className="identity-switch">Joining an existing workspace? Open the invitation in your email.</p>
        </>}
        {activeMode === "invite" && <button type="button" className="text-button" disabled={pending}
          onClick={() => setInviteSignIn(!inviteSignIn)}>{inviteSignIn ? "Create a new account" : "Sign in with my account"}</button>}
        {activeMode === "forgot" && <Link href="/signin">Back to sign-in</Link>}
      </form>}
      {stage === "verify" && <div className="identity-form">
        <p>Verify <strong>{email}</strong> using the link from MY CONNECT, then continue here.</p>
        {activeMode === "invite" && <p>Keep your original invitation open so we can finish joining your workspace.</p>}
        <button type="button" className="primary" disabled={pending} onClick={() => void run(async () => {
          const user = currentUser();
          await user.reload();
          if (!user.emailVerified) throw new Error("Your email is still unverified. Open the link in your inbox and try again.");
          await continueWith(user, inviteToken);
        })}>Continue after verifying</button>
        <button type="button" disabled={pending} onClick={() => void run(() => requestVerification(currentUser()))}>Resend verification email</button>
        <button type="button" className="text-button" disabled={pending} onClick={() => void run(() => returnToSignIn())}>Use a different account</button>
      </div>}
      {stage === "setup" && draft && <form className="identity-form" onSubmit={submit(provision)}>
        <FormField id="owner-name" label="Your full name">
          <input id="owner-name" name="name" autoComplete="name" required maxLength={150}
            value={draft.name} onChange={(event) => setDraft({ ...draft, name: event.target.value })} />
        </FormField>
        <FormField id="organization" label="Workspace name">
          <input id="organization" name="organization" autoComplete="organization" required maxLength={150}
            value={draft.organization} onChange={(event) => setDraft({ ...draft, organization: event.target.value })} />
        </FormField>
        <FormField id="branch" label="First branch">
          <input id="branch" name="branch" required maxLength={150}
            value={draft.branch} onChange={(event) => setDraft({ ...draft, branch: event.target.value })} />
          <small>This can be a location or an operating unit.</small>
        </FormField>
        <FormField id="timezone" label="Business time zone">
          <input id="timezone" name="timezone" list="timezones" required maxLength={100}
            value={draft.timezone} onChange={(event) => setDraft({ ...draft, timezone: event.target.value })} />
          <datalist id="timezones">{["UTC", ...Intl.supportedValuesOf("timeZone")].map((zone) => <option key={zone} value={zone} />)}</datalist>
        </FormField>
        <fieldset className={styles.choices}>
          <legend>What would you like to set up first?</legend>
          {priorities.map(({ id, label }) => <label key={id}><input type="radio" name="priority" value={id}
            checked={draft.priority === id} onChange={() => setDraft({ ...draft, priority: id })} />{label}</label>)}
        </fieldset>
        <button type="submit" className="primary" disabled={pending}>{pending ? "Saving your workspace…" : "Continue"}</button>
      </form>}
      {stage === "enroll" && (enrolment ? <form className="identity-form" onSubmit={submit(async (values) => {
        await multiFactor(currentUser()).enroll(TotpMultiFactorGenerator.assertionForEnrollment(enrolment.secret, String(values.get("code"))), "Authenticator");
        await returnToSignIn("Authenticator added. Sign in again to verify your code.");
      })}>
        <p>Scan this code with your authenticator app, or enter the setup key there.</p>
        <Image src={enrolment.qr} width={176} height={176} alt="Authenticator setup QR code" className={styles.qr} unoptimized />
        <details><summary>Use a setup key instead</summary><code className={styles.key}>{enrolment.secret.secretKey}</code></details>
        <AuthenticatorCode />
        <button type="submit" className="primary" disabled={pending}>Confirm authenticator</button>
        <button type="button" disabled={pending} onClick={() => void run(setupAuthenticator)}>Generate a new code</button>
      </form> : <div className="identity-form">
        <p>Administrator access requires a six-digit code from an authenticator app.</p>
        <button type="button" className="primary" disabled={pending} onClick={() => void run(setupAuthenticator)}>Set up authenticator</button>
        <button type="button" className="text-button" disabled={pending} onClick={() => void run(() => returnToSignIn())}>Back to sign-in</button>
      </div>)}
      {stage === "challenge" && resolver && <form className="identity-form" onSubmit={submit(async (values) => {
        const factor = String(values.get("factor") ?? "");
        if (!factor) throw new Error("No compatible authenticator is enrolled for this account.");
        const assertion = TotpMultiFactorGenerator.assertionForSignIn(factor, String(values.get("code")));
        const { user } = await resolver.resolveSignIn(assertion);
        setResolver(undefined);
        try {
          await continueWith(user, inviteToken);
        } catch (cause) {
          setStage("credentials");
          throw cause;
        }
      })}>
        <FormField id="factor" label="Authenticator">
          <select id="factor" name="factor" required>
            {resolver.hints.filter((hint) => hint.factorId === TotpMultiFactorGenerator.FACTOR_ID).map((hint) =>
              <option key={hint.uid} value={hint.uid}>{hint.displayName ?? "Authenticator"}</option>)}
          </select>
        </FormField>
        <AuthenticatorCode />
        <button type="submit" className="primary" disabled={pending}>Verify</button>
        <button type="button" className="text-button" disabled={pending} onClick={() => { setResolver(undefined); setStage("credentials"); setError(""); }}>Back to sign-in</button>
      </form>}
      {stage === "reset_sent" && <p role="status">If an account exists for that address, Firebase will send a password reset link. <Link href="/signin">Back to sign-in</Link></p>}
      {stage === "invitation_required" && <div className="identity-form">
        <p>Open the original workspace invitation from your email to finish joining.</p>
        <button type="button" className="text-button" disabled={pending} onClick={() => void run(() => returnToSignIn())}>Use a different account</button>
      </div>}
      {stage === "existing_account" && <p>This address belongs to an existing workspace account. <Link href="/?auth=legacy">Use your existing sign-in</Link></p>}
    </AuthSection>
  );
}

function currentUser(): User {
  const user = firebaseAuth().currentUser;
  if (!user) throw new Error("Sign in again to continue.");
  return user;
}

function AuthenticatorCode() {
  return <FormField id="code" label="Authenticator code">
    <input id="code" name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} required />
  </FormField>;
}
