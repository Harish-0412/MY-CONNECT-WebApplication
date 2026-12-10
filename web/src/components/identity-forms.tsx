"use client";

import Image from "next/image";
import Link from "./app-link";
import { useState, type FormEvent, type ReactNode } from "react";
import { api, type LoginState } from "../lib/api";
import ProjectLogo from "./project-logo";
import FormField from "./form-field";
import AuthSection from "./ui/auth-section";

export function IdentityPanel({ title, children }: { title: string; children: ReactNode }) {
  return (
    <main className="identity-layout">
      <section className="identity-panel" aria-labelledby="identity-title">
        <Link href="/welcome" className="identity-brand"><ProjectLogo width={64} /></Link>
        <h1 id="identity-title">{title}</h1>
        {children}
      </section>
    </main>
  );
}

export function SignIn({ challenge, onState, onStatus }: { onStatus: (status: string) => void; challenge: boolean; onState: (state: LoginState) => Promise<void> }) {
  const [pending, setPending] = useState(false);
  const [recovery, setRecovery] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);
    setPending(true);
    setError("");
    try {
      onStatus(challenge ? "Verifying your sign-in…" : "Signing in…");
      const state = challenge
        ? await api.challenge({ code: String(fields.get("code")), recovery })
        : await api.login({ email: String(fields.get("email")), password: String(fields.get("password")) });
      await onState(state);
    } catch (cause) {
      setError(message(cause));
    } finally {
      onStatus("");
      setPending(false);
    }
  }

  return (
    <AuthSection title={challenge ? "Verify your sign-in" : "Sign in"} description={challenge ? undefined : "Use your existing MY CONNECT workspace credentials."}>
      <form className="identity-form" onSubmit={(event) => void submit(event)}>
        {challenge ? (
          <FormField id="code" label={recovery ? "Recovery code" : "Authenticator code"}>
            <input id="code" name="code" required autoComplete="one-time-code" inputMode={recovery ? "text" : "numeric"} />
          </FormField>
        ) : (
          <>
            <FormField id="email" label="Email"><input id="email" name="email" type="email" required autoComplete="username" /></FormField>
            <FormField id="password" label="Password"><input id="password" name="password" type="password" required autoComplete="current-password" /></FormField>
          </>
        )}
        {error && <p role="alert" className="error">{error}</p>}
        <button className="primary" type="submit" disabled={pending}>{challenge ? "Verify" : "Sign in"}</button>
        {challenge ? (
          <>
            <button type="button" className="text-button" onClick={() => { setRecovery(!recovery); setError(""); }}>
              {recovery ? "Use an authenticator code" : "Use a recovery code"}
            </button>
            <button type="button" className="text-button" disabled={pending} onClick={() => { void api.signOut().then(() => window.location.reload()).catch((cause) => setError(message(cause))); }}>Back to sign-in</button>
          </>
        ) : (
          <>
            <Link href="/forgot-password?auth=legacy">Forgot password?</Link>
            <p className="identity-switch">New to MY CONNECT? <Link href="/register">Create a workspace</Link></p>
          </>
        )}
      </form>
    </AuthSection>
  );
}

export function Enrollment({ onComplete, onSignOut }: { onComplete: () => Promise<void>; onSignOut: () => Promise<void> }) {
  const [setup, setSetup] = useState<{ secret: string; qr_code: string } | null>(null);
  const [codes, setCodes] = useState<string[]>([]);
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");

  async function run(action: () => Promise<void>) {
    setPending(true);
    setError("");
    try { await action(); } catch (cause) { setError(message(cause)); } finally { setPending(false); }
  }

  return (
    <IdentityPanel title={codes.length ? "Save your recovery codes" : "Secure your account"}>
      <div className="identity-form">
        {codes.length ? (
          <>
            <p>Store these one-time codes somewhere safe. You can use a code if you lose access to your authenticator.</p>
            <ul aria-label="Recovery codes" className="recovery-codes">{codes.map((code) => <li key={code}><code>{code}</code></li>)}</ul>
            <button className="primary" type="button" disabled={pending} onClick={() => void run(onComplete)}>Continue to workspace</button>
          </>
        ) : setup ? (
          <form className="identity-form" onSubmit={(event) => {
            event.preventDefault();
            const code = String(new FormData(event.currentTarget).get("code"));
            void run(async () => setCodes((await api.confirmEnrollment(code)).recovery_codes));
          }}>
            <p>Scan the QR code with your authenticator app, or enter the setup key manually.</p>
            <Image unoptimized src={setup.qr_code} alt="Authenticator setup QR code" width={220} height={220} />
            <p>Setup key <code data-testid="authenticator-secret">{setup.secret}</code></p>
            <FormField id="code" label="Authenticator code">
              <input id="code" name="code" required inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" />
            </FormField>
            <button className="primary" type="submit" disabled={pending}>Confirm authenticator</button>
          </form>
        ) : (
          <>
            <p>Administrators set up an authenticator before accessing the workspace.</p>
            <button className="primary" type="button" disabled={pending} onClick={() => void run(async () => setSetup(await api.beginEnrollment()))}>Set up authenticator</button>
          </>
        )}
        {error && <p role="alert" className="error">{error}</p>}
        {!codes.length && <button className="text-button" type="button" disabled={pending} onClick={() => void run(onSignOut)}>Sign out</button>}
      </div>
    </IdentityPanel>
  );
}

export function PasswordWorkflow({ mode }: { mode: "invite" | "forgot" | "reset" }) {
  const [pending, setPending] = useState(false);
  const [done, setDone] = useState(false);
  const [error, setError] = useState("");
  const title = mode === "invite" ? "Activate your account" : mode === "forgot" ? "Recover your account" : "Set a new password";

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setError("");
    setPending(true);
    try {
      if (mode === "forgot") {
        await api.requestReset(String(form.get("email")));
      } else {
        const link = new URLSearchParams(window.location.hash.slice(1));
        const token = link.get("token");
        const email = link.get("email");
        if (!token || (mode === "reset" && !email)) throw new Error("Open the secure link from your email to continue.");
        const payload = { token, password: String(form.get("password")), password_confirmation: String(form.get("confirm")) };
        if (mode === "invite") await api.activate(payload);
        else await api.resetPassword({ ...payload, email: email! });
        window.history.replaceState(null, "", window.location.pathname);
      }
      setDone(true);
    } catch (cause) {
      setError(message(cause));
    } finally {
      setPending(false);
    }
  }

  return (
    <IdentityPanel title={title}>
      {process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" && <p>Account form preview. Email delivery and password changes require the live workspace.</p>}
      {done ? (
        <div className="identity-form">
          <p role="status">
            {mode === "forgot" ? "If the account is eligible, you’ll receive a password reset email."
              : mode === "invite" ? "Your account is activated. You can now sign in." : "Your password has been changed."}
          </p>
          <Link href="/?auth=legacy">Go to sign-in</Link>
        </div>
      ) : (
        <form className="identity-form" onSubmit={(event) => void submit(event)}>
          {mode === "forgot" ? (
            <FormField id="email" label="Email"><input id="email" name="email" type="email" required autoComplete="email" /></FormField>
          ) : (
            <>
              <FormField id="password" label="New password"><input id="password" name="password" type="password" required autoComplete="new-password" /></FormField>
              <FormField id="confirm" label="Confirm password"><input id="confirm" name="confirm" type="password" required autoComplete="new-password" /></FormField>
            </>
          )}
          {error && <p role="alert" className="error">{error}</p>}
          <button className="primary" type="submit" disabled={pending}>{mode === "forgot" ? "Send reset link" : mode === "invite" ? "Activate account" : "Save password"}</button>
          <Link href="/?auth=legacy">Back to sign-in</Link>
        </form>
      )}
    </IdentityPanel>
  );
}

export function message(cause: unknown): string {
  return cause instanceof Error ? cause.message : "The request could not be completed.";
}
