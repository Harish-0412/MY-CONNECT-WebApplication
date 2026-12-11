"use client";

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

export function SignIn({ onState, onStatus }: { onStatus: (status: string) => void; onState: (state: LoginState) => Promise<void> }) {
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);
    setPending(true);
    setError("");
    try {
      onStatus("Signing in…");
      const state = await api.login({ email: String(fields.get("email")), password: String(fields.get("password")) });
      await onState(state);
    } catch (cause) {
      setError(message(cause));
    } finally {
      onStatus("");
      setPending(false);
    }
  }

  return (
    <AuthSection title="Sign in" description="Use your existing MY CONNECT workspace credentials.">
      <form className="identity-form" onSubmit={(event) => void submit(event)}>
        <FormField id="email" label="Email"><input id="email" name="email" type="email" required autoComplete="username" /></FormField>
        <FormField id="password" label="Password"><input id="password" name="password" type="password" required autoComplete="current-password" /></FormField>
        {error && <p role="alert" className="error">{error}</p>}
        <button className="primary" type="submit" disabled={pending}>Sign in</button>
        <Link href="/forgot-password?auth=legacy">Forgot password?</Link>
        <p className="identity-switch">New to MY CONNECT? <Link href="/register">Create a workspace</Link></p>
      </form>
    </AuthSection>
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
