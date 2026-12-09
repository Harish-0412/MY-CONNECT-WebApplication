"use client";

import { useCallback, useEffect, useState } from "react";
import { ApiError, type Pagination } from "../lib/api";
import { message } from "./identity-forms";

export function usePanel<T>(load: () => Promise<T>, onSessionExpired: () => void) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [version, setVersion] = useState(0);
  const refresh = useCallback(() => setVersion((previous) => previous + 1), []);
  const report = useCallback((cause: unknown) => {
    if (cause instanceof ApiError && cause.status === 401) onSessionExpired();
    else setError(message(cause));
  }, [onSessionExpired]);

  useEffect(() => {
    let current = true;
    load().then((result) => { if (current) setData(result); }).catch((cause) => {
      if (current) { setData(null); report(cause); }
    });
    return () => { current = false; };
  }, [load, version, report]);

  async function run<T>(action: () => Promise<T>, success: string, close: () => void): Promise<T | undefined> {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const result = await action();
      close();
      setNotice(success);
      refresh();
      return result;
    } catch (cause) {
      if (cause instanceof ApiError && (cause.code === "CONFLICT" || cause.status === 404)) {
        close();
        setData(null);
        setError("The record changed or is unavailable. Review the refreshed list before continuing.");
        refresh();
      } else report(cause);
      return undefined;
    } finally { setBusy(false); }
  }
  return { data, error, notice, busy, run, refresh, clear: () => { setError(""); setNotice(""); } };
}

export function Feedback({ error, notice }: { error: string; notice: string }) {
  return <>{error && <p className="form-feedback error" role="alert">{error}</p>}
    {notice && <p className="form-feedback" role="status">{notice}</p>}</>;
}

export function PageControls({ meta, change, label }: { meta: Pagination; change: (page: number) => void; label: string }) {
  if (meta.total <= meta.per_page && meta.page === 1) return null;
  return <nav className="pagination" aria-label={label}>
    <button type="button" disabled={meta.page <= 1} onClick={() => change(meta.page - 1)}>Previous</button>
    <span>Page {meta.page}</span>
    <button type="button" disabled={meta.page * meta.per_page >= meta.total} onClick={() => change(meta.page + 1)}>Next</button>
  </nav>;
}
