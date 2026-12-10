"use client";

import { useCallback, useState, type FormEvent } from "react";
import { api, type RetryPolicy } from "../lib/api";
import { Feedback, PageControls, usePanel } from "./management-panel";
import styles from "./schedules.module.css";

const scheduleTypes = ["one_time", "daily", "weekly", "monthly"] as const;
const backoffTypes = ["linear", "exponential", "fixed"] as const;

export default function Schedules({ onSessionExpired, canManage = false }: { onSessionExpired: () => void; canManage?: boolean }) {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("");
  const [creating, setCreating] = useState(false);
  const [selected, setSelected] = useState<string | null>(null);
  const [month, setMonth] = useState(() => new Date(new Date().getFullYear(), new Date().getMonth(), 1));
  const [calendarSpan, setCalendarSpan] = useState<"month" | "week">("month");

  const load = useCallback(() => api.schedules(page, status), [page, status]);
  const panel = usePanel(load, onSessionExpired);
  const upcoming = usePanel(useCallback(() => api.scheduleUpcoming(48), []), onSessionExpired);
  const context = usePanel(useCallback(() => api.scheduleContext(), []), onSessionExpired);
  const calendar = usePanel(useCallback(() => {
    const [start, end] = calendarRange(month, calendarSpan);
    return api.scheduleCalendar(start.toISOString(), end.toISOString());
  }, [month, calendarSpan]), onSessionExpired);
  const [rangeStart, rangeEnd] = calendarRange(month, calendarSpan);

  return <section className={`${styles.shell} directory`} aria-labelledby="schedules-title">
    <header className={`${styles.hero} section-actions`}>
      <div><span className={styles.kicker}>REMINDER PLANNING</span><h2 id="schedules-title">A clear view of every reminder</h2><p>Plan follow-ups, review upcoming runs, and repair older schedules.</p></div>
      {canManage && <button type="button" className={styles.primary} onClick={() => setCreating(!creating)}>{creating ? "Close form" : "New schedule"}</button>}
    </header>
    <div className={`${styles.body} management-body`}>
      <Feedback error={panel.error || upcoming.error || calendar.error} notice={panel.notice} />
      {context.data && <p className="sla-note">Schedules recur in the organization time zone: <strong>{context.data.timezone}</strong>. Enter start times in your device time zone.</p>}

      {creating && <ScheduleForm
        onSessionExpired={onSessionExpired}
        done={() => { setCreating(false); panel.refresh(); upcoming.refresh(); calendar.refresh(); }}
      />}

      <div className={`${styles.filter} section-actions`}>
        <label>Status
          <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
            <option value="">All</option>
            <option value="active">active</option>
            <option value="paused">paused</option>
            <option value="completed">completed</option>
            <option value="cancelled">cancelled</option>
          </select>
        </label>
      </div>

      {upcoming.data && upcoming.data.length > 0 && <div className={styles.card}>
        <h3>Upcoming in next 48 hours</h3>
        <ul className="structure-list">
          {upcoming.data.map((s) => <li key={s.id}>
            <strong>{s.title}</strong> · {new Date(s.next_run_at ?? s.starts_at).toLocaleString()} · {s.schedule_type}
          </li>)}
        </ul>
      </div>}

      <div className={`${styles.card} calendar-panel`}>
        <div className={styles.calendarHead}><div><span className={styles.kicker}>OCCURRENCE CALENDAR</span><h3>{calendarSpan === "month" ? month.toLocaleString(undefined, { month: "long", year: "numeric" }) : `${rangeStart.toLocaleDateString()} – ${new Date(rangeEnd.getTime() - 1).toLocaleDateString()}`}</h3><p>Every planned and delivered run in this window.</p></div><div className={styles.monthNav}><select aria-label="Calendar window" value={calendarSpan} onChange={(event) => { setCalendarSpan(event.target.value as "month" | "week"); setMonth(new Date()); }}><option value="month">Month</option><option value="week">Week</option></select><button type="button" aria-label="Previous period" onClick={() => setMonth(calendarSpan === "month" ? new Date(month.getFullYear(), month.getMonth() - 1, 1) : new Date(month.getFullYear(), month.getMonth(), month.getDate() - 7))}>‹</button><button type="button" onClick={() => setMonth(new Date())}>Today</button><button type="button" aria-label="Next period" onClick={() => setMonth(calendarSpan === "month" ? new Date(month.getFullYear(), month.getMonth() + 1, 1) : new Date(month.getFullYear(), month.getMonth(), month.getDate() + 7))}>›</button></div></div>
        {calendar.data?.data.length ? <div className={styles.occurrences}>{calendar.data.data.map((event) => <button type="button" key={event.id} className={styles.occurrence} onClick={() => setSelected(event.schedule_id)}><time dateTime={event.start}>{new Date(event.start).toLocaleDateString(undefined, { day: "2-digit", month: "short" })}<small>{new Date(event.start).toLocaleTimeString(undefined, { hour: "2-digit", minute: "2-digit" })}</small></time><span><strong>{event.title}</strong><small>{event.resource.category} · {event.resource.type} · {event.resource.timezone}</small></span><em data-delivery={event.resource.delivery}>{event.resource.delivery}</em></button>)}</div> : <p>No occurrences in this month.</p>}
      </div>
      {panel.data?.data.length ? <div className={`${styles.tableWrap} table-scroll`}><table>
        <caption>Reminder schedules</caption>
        <thead><tr>
          <th scope="col">Title</th>
          <th scope="col">Type</th>
          <th scope="col">Starts</th>
          <th scope="col">Status</th>
          <th scope="col">Retry policy</th>
          <th scope="col">Action</th>
        </tr></thead>
        <tbody>{panel.data.data.map((s) => (
          <tr key={s.id}>
            <td><strong>{s.title}</strong></td>
            <td>{s.schedule_type}{s.cron_expression ? ` (${s.cron_expression})` : ""}</td>
            <td><time dateTime={s.starts_at}>{new Date(s.starts_at).toLocaleString()}</time></td>
            <td><span className={`status-badge status-${s.status}`}>{s.status}</span></td>
            <td>{s.retry_policy.backoff_type} · {s.retry_policy.max_attempts} attempts · {s.retry_policy.initial_delay_seconds}s</td>
            <td><button type="button" onClick={() => setSelected(s.id)}>Open</button></td>
          </tr>
        ))}</tbody>
      </table></div> : <p>No schedules in this scope.</p>}

      {panel.data && <PageControls meta={panel.data.meta} change={setPage} label="Schedule pages" />}
      {selected && <ScheduleDetail id={selected} close={() => setSelected(null)} onSessionExpired={onSessionExpired} refresh={panel.refresh} canManage={canManage} />}
    </div>
  </section>;
}

function ScheduleForm({ onSessionExpired, done }: { onSessionExpired: () => void; done: () => void }) {
  const [pending, setPending] = useState(false);
  const [error, setError] = useState("");
  const [backoff, setBackoff] = useState<"linear" | "exponential" | "fixed">("exponential");
  const [maxAttempts, setMaxAttempts] = useState(3);
  const [initialDelay, setInitialDelay] = useState(60);
  const recipients = usePanel(useCallback(() => api.scheduleRecipients(), []), onSessionExpired);

  const previewDelays = calculateDelays(backoff, maxAttempts, initialDelay);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const text = (k: string) => String(form.get(k) ?? "").trim();

    setPending(true);
    setError("");
    try {
      const policy: RetryPolicy = {
        max_attempts: maxAttempts,
        backoff_type: backoff,
        initial_delay_seconds: initialDelay,
        max_delay_seconds: text("max_delay") ? Number(text("max_delay")) : null,
        jitter_percent: Number(text("jitter") || 0),
        retry_on_statuses: ["failed", "bounced", "timeout"],
      };

      await api.scheduleCreate({
        title: text("title"),
        recipient_employee_id: text("recipient"),
        schedule_type: text("schedule_type") as typeof scheduleTypes[number],
        starts_at: new Date(text("starts_at")).toISOString(),
        ends_at: text("ends_at") ? new Date(text("ends_at")).toISOString() : undefined,
        notification_category: text("category"),
        notification_template: {
          title: text("notif_title") || undefined,
          body: text("notif_body") || undefined,
        },
        retry_policy: policy,
        escalation_rules: text("escalate_after") ? {
          after_minutes: Number(text("escalate_after")),
          levels: [
            { role: "team_leader", delay_minutes: Number(text("escalate_after")) },
            { role: "branch_admin", delay_minutes: Number(text("escalate_after")) * 2 },
          ],
        } : undefined,
      });
      done();
    } catch (cause) {
      if (cause instanceof Error && "status" in cause && (cause as {status: number}).status === 401) onSessionExpired();
      else setError(cause instanceof Error ? cause.message : "The schedule could not be created.");
    } finally {
      setPending(false);
    }
  }

  return <form onSubmit={submit}>
    <fieldset className="workforce-fields" disabled={pending}>
      <legend>Create reminder schedule</legend>
      <label>Title<input name="title" required maxLength={200} /></label>
      <label>Schedule type<select name="schedule_type">
        {scheduleTypes.map((t) => <option key={t} value={t}>{t}</option>)}
      </select></label>
      <label>Recipient<select name="recipient" required defaultValue="">
        <option value="" disabled>Choose an active employee</option>
        {(recipients.data ?? []).map((recipient) => <option key={recipient.id} value={recipient.id}>{recipient.name}</option>)}
      </select></label>
      <Feedback error={recipients.error} notice="" />
      <label>Starts at<input name="starts_at" type="datetime-local" required /></label>
      <label>Ends at<input name="ends_at" type="datetime-local" /></label>
      <label>Notification category<input name="category" required placeholder="crm" maxLength={50} /></label>
      <label>Notification title<input name="notif_title" maxLength={200} required /></label>
      <label>Notification body<textarea name="notif_body" maxLength={1000} required /></label>

      <fieldset className="nested-fieldset">
        <legend>Retry policy (detailed)</legend>
        <label>Backoff type<select value={backoff} onChange={(e) => setBackoff(e.target.value as typeof backoff)}>
          {backoffTypes.map((b) => <option key={b} value={b}>{b}</option>)}
        </select></label>
        <label>Max attempts<input type="number" min={0} max={10} value={maxAttempts}
          onChange={(e) => setMaxAttempts(Number(e.target.value))} required /></label>
        <label>Initial delay (seconds)<input type="number" min={30} value={initialDelay}
          onChange={(e) => setInitialDelay(Number(e.target.value))} required /></label>
        <label>Max delay (seconds, optional)<input name="max_delay" type="number" min={30} placeholder="3600" /></label>
        <label>Jitter percent (0-50)<input name="jitter" type="number" min={0} max={50} defaultValue={0} /></label>
        <div className="retry-preview">
          <strong>Retry delays preview:</strong>
          <ul>{previewDelays.map((d, i) => <li key={i}>Attempt {i + 1}: after {d}s</li>)}</ul>
          <p>Total max wait: {previewDelays.reduce((a, b) => a + b, 0)}s</p>
        </div>
      </fieldset>

      <label>Escalate after (minutes, optional)<input name="escalate_after" type="number" min={5} placeholder="60" /></label>

      {error && <p className="form-feedback error" role="alert">{error}</p>}
      <div className="form-actions"><button className="primary">Create schedule</button></div>
    </fieldset>
  </form>;
}

function ScheduleDetail({ id, close, onSessionExpired, refresh, canManage }: {
  id: string;
  close: () => void;
  onSessionExpired: () => void;
  refresh: () => void;
  canManage: boolean;
}) {
  const panel = usePanel(useCallback(async () => {
    return api.scheduleShow(id);
  }, [id]), onSessionExpired);
  const recipients = usePanel(useCallback(() => canManage ? api.scheduleRecipients() : Promise.resolve([]), [canManage]), onSessionExpired);

  const s = panel.data;
  const delays = s ? calculateDelays(s.retry_policy.backoff_type, s.retry_policy.max_attempts, s.retry_policy.initial_delay_seconds, s.retry_policy.max_delay_seconds ?? undefined) : [];

  async function updateStatus(status: "active" | "paused" | "cancelled") {
    await panel.run(async () => {
      await api.scheduleUpdate(id, { status });
      return null;
    }, "Schedule updated.", () => refresh());
  }

  async function repair(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    await panel.run(async () => {
      await api.scheduleUpdate(id, {
        recipient_employee_id: String(form.get("recipient")),
        starts_at: new Date(String(form.get("starts_at"))).toISOString(),
        notification_template: {
          title: String(form.get("title") ?? "").trim(),
          body: String(form.get("body") ?? "").trim(),
        },
        status: "active",
      });
      return null;
    }, "Schedule repaired and resumed.", refresh);
  }

  return <section aria-label="Schedule detail" className="detail-panel">
    <div className="section-actions">
      <h3>{s?.title ?? "Schedule"}</h3>
      <button type="button" onClick={close}>Close</button>
    </div>
    <Feedback error={panel.error} notice={panel.notice} />
    {s && <>
      <div className="detail-grid">
        <div><strong>Type:</strong> {s.schedule_type}</div>
        <div><strong>Status:</strong> {s.status}</div>
        <div><strong>Starts:</strong> {new Date(s.starts_at).toLocaleString()}</div>
        {s.next_run_at && <div><strong>Next run:</strong> {new Date(s.next_run_at).toLocaleString()}</div>}
        {s.ends_at && <div><strong>Ends:</strong> {new Date(s.ends_at).toLocaleString()}</div>}
        <div><strong>Category:</strong> {s.notification_category}</div>
        {s.timezone && <div><strong>Time zone:</strong> {s.timezone}</div>}
      </div>

      <h4>Retry policy</h4>
      <div className="detail-grid">
        <div><strong>Backoff:</strong> {s.retry_policy.backoff_type}</div>
        <div><strong>Max attempts:</strong> {s.retry_policy.max_attempts}</div>
        <div><strong>Initial delay:</strong> {s.retry_policy.initial_delay_seconds}s</div>
        {s.retry_policy.max_delay_seconds && <div><strong>Max delay:</strong> {s.retry_policy.max_delay_seconds}s</div>}
        <div><strong>Jitter:</strong> {s.retry_policy.jitter_percent ?? 0}%</div>
        <div><strong>Retry on:</strong> {(s.retry_policy.retry_on_statuses ?? []).join(", ")}</div>
      </div>
      <p>Delay sequence: {delays.join("s → ")}s · Total: {delays.reduce((a, b) => a + b, 0)}s</p>

      {s.escalation_rules && <div>
        <h4>Escalation rules</h4>
        <p>After {s.escalation_rules.after_minutes} minutes unacknowledged:</p>
        <ul>{(s.escalation_rules.levels ?? []).map((l, i) => <li key={i}>{l.role} after {l.delay_minutes} minutes</li>)}</ul>
      </div>}

      {canManage && !s.recipient_employee_id && <form onSubmit={(event) => void repair(event)} className="nested-fieldset">
        <h4>Complete this older schedule</h4><p>Select a recipient and a new start time before delivery can resume.</p>
        <label>Recipient<select name="recipient" required defaultValue=""><option value="" disabled>Choose an active employee</option>{(recipients.data ?? []).map((recipient) => <option key={recipient.id} value={recipient.id}>{recipient.name}</option>)}</select></label>
        <label>New start<input name="starts_at" type="datetime-local" required /></label>
        <label>Notification title<input name="title" required maxLength={200} defaultValue={s.notification_template?.title ?? s.title} /></label>
        <label>Notification body<textarea name="body" required maxLength={1000} defaultValue={s.notification_template?.body ?? ""} /></label>
        <Feedback error={recipients.error} notice="" /><button type="submit" disabled={panel.busy}>Save and resume</button>
      </form>}
      {canManage && s.recipient_employee_id && <div className="form-actions">
        {s.status === "active" && <button type="button" onClick={() => void updateStatus("paused")}>Pause</button>}
        {s.status === "paused" && <button type="button" onClick={() => void updateStatus("active")}>Resume</button>}
        {s.status !== "cancelled" && <button type="button" onClick={() => void updateStatus("cancelled")}>Cancel</button>}
      </div>}
    </>}
  </section>;
}

function calculateDelays(backoff: string, maxAttempts: number, initial: number, maxDelay?: number): number[] {
  const delays: number[] = [];
  for (let i = 0; i < maxAttempts; i++) {
    let d = backoff === "linear" ? initial * (i + 1)
      : backoff === "exponential" ? initial * (2 ** i)
      : initial;
    if (maxDelay && d > maxDelay) d = maxDelay;
    delays.push(d);
  }
  return delays;
}

function calendarRange(anchor: Date, span: "month" | "week"): [Date, Date] {
  if (span === "month") return [new Date(anchor.getFullYear(), anchor.getMonth(), 1), new Date(anchor.getFullYear(), anchor.getMonth() + 1, 1)];
  const start = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate());
  start.setDate(start.getDate() - (start.getDay() + 6) % 7);
  const end = new Date(start);
  end.setDate(end.getDate() + 7);
  return [start, end];
}
