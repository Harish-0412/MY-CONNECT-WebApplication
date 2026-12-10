"use client";

import { useCallback, useState } from "react";
import { api } from "../lib/api";
import { Feedback, usePanel } from "./management-panel";
import styles from "./delivery-operations.module.css";

export default function DeliveryOperations({ onSessionExpired, canRunProof }: { onSessionExpired: () => void; canRunProof: boolean }) {
  const panel = usePanel(useCallback(() => api.deliveryOperations(), []), onSessionExpired);
  const proof = usePanel(useCallback(() => canRunProof ? api.tier4Proof() : Promise.resolve(null), [canRunProof]), onSessionExpired);
  const [reason, setReason] = useState("");

  async function recover(kind: "notification" | "schedule", id: string) {
    await panel.run(async () => {
      await api.recoverDelivery(kind, id, reason);
      return api.deliveryOperations();
    }, "Recovery requested and recorded.", () => {});
    setReason("");
  }

  const data = panel.data;
  async function runProof() {
    await proof.run(async () => { await api.runTier4Proof(); return api.tier4Proof(); }, "Staging proof recorded.", () => {});
  }
  return <section className={styles.shell} aria-labelledby="delivery-ops-title">
    <div className={styles.hero}><div><span className={styles.kicker}>DELIVERY OPERATIONS</span><h2 id="delivery-ops-title">Keep every reminder moving</h2><p>Review live worker runs, failed inbox delivery, and schedules waiting for the worker.</p></div><button type="button" onClick={panel.refresh}>Refresh status</button></div>
    <Feedback error={panel.error} notice={panel.notice} />
    {data && <>
      <div className={styles.metrics}>
        <div><strong>{data.counts.failed_notifications}</strong><span>Failed notifications</span></div>
        <div><strong>{data.counts.stalled_schedules}</strong><span>Late schedules</span></div>
        <div><strong>{data.counts.pending_retries}</strong><span>Retries scheduled</span></div>
      </div>
      <div className={styles.card}><h3>Worker health</h3><p>Last completed run for each delivery job. A recorded failure needs an operator to review the queue worker.</p><div className={styles.workerGrid}>{data.workers.length ? data.workers.map((worker) => {
        const failed = worker.last_failed_at && (!worker.last_completed_at || new Date(worker.last_failed_at) > new Date(worker.last_completed_at));
        return <div key={worker.job} className={styles.worker}><strong>{worker.job}</strong><span className={failed ? styles.bad : styles.good}>{failed ? "Failed" : worker.last_completed_at ? "Running history" : "Never completed"}</span><small>Last completed: {worker.last_completed_at ? new Date(worker.last_completed_at).toLocaleString() : "—"}</small>{failed && <small>{worker.last_error_type}</small>}</div>;
      }) : <p>No worker run has been recorded yet.</p>}</div></div>
      <div className={styles.card}><h3>Queue, inbox &amp; SLA alignment</h3><p>Counts are calculated from saved tasks, notification records, and delivery history in this scope.</p><div className={styles.workerGrid}>
        <div className={styles.worker}><strong>SLA before task due</strong><span className={data.consistency.sla_before_due ? styles.bad : styles.good}>{data.consistency.sla_before_due} issues</span></div>
        <div className={styles.worker}><strong>Stale task reminders</strong><span className={data.consistency.stale_task_reminders ? styles.bad : styles.good}>{data.consistency.stale_task_reminders} issues</span></div>
        <div className={styles.worker}><strong>Inbox without delivery log</strong><span className={data.consistency.inbox_without_delivery_log ? styles.bad : styles.good}>{data.consistency.inbox_without_delivery_log} issues</span></div>
      </div></div>
      <div className={styles.card}><div className={styles.heading}><div><h3>Recovery queue</h3><p>Only the organization’s visible delivery records appear here. Recovery actions are audited.</p></div><span>Channel: {data.channels.join(", ")}</span></div>
        <label className={styles.reason}>Reason for recovery<input value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Describe the issue and the intended retry" maxLength={500} /></label>
        <div className={styles.rows}>
          {data.failed_notifications.map((item) => <div className={styles.row} key={item.notification_key}><div><span className={styles.tag}>FAILED INBOX</span><strong>{item.title}</strong><small>Attempts {item.retry_attempts}/{item.max_retries} · {item.next_retry_at ? `Next retry ${new Date(item.next_retry_at).toLocaleString()}` : "No retry scheduled"}</small></div><button type="button" disabled={reason.trim().length < 3 || panel.busy || item.max_retries < 1} onClick={() => void recover("notification", item.notification_key)}>Queue retry</button></div>)}
          {data.stalled_schedules.map((item) => <div className={styles.row} key={item.schedule_key}><div><span className={styles.tag}>LATE SCHEDULE</span><strong>{item.title}</strong><small>Due {new Date(item.next_run_at).toLocaleString()}</small></div><button type="button" disabled={reason.trim().length < 3 || panel.busy} onClick={() => void recover("schedule", item.schedule_key)}>Deliver now</button></div>)}
          {!data.failed_notifications.length && !data.stalled_schedules.length && <p className={styles.empty}>No delivery issues in this scope.</p>}
        </div>
      </div>
    </>}
    {canRunProof && <div className={styles.card}><div className={styles.heading}><div><span className={styles.kicker}>RELEASE EVIDENCE</span><h3>Tier 4 staging proof</h3><p>Checks a real organization’s recent worker runs, schedule and SLA task deliveries, saved rules, and data alignment.</p></div><button type="button" disabled={proof.data?.environment !== "staging" || proof.busy} onClick={() => void runProof()}>Run staging proof</button></div>
      <Feedback error={proof.error} notice={proof.notice} />
      <p>Environment: <strong>{proof.data?.environment ?? "Loading"}</strong> · Latest result: <strong>{proof.data?.latest_run?.status ?? "No proof recorded"}</strong></p>
      {proof.data?.latest_run && <><p>Checked {new Date(proof.data.latest_run.checked_at).toLocaleString()}</p><div className={styles.workerGrid}>{proof.data.latest_run.checks.map((check) => <div className={styles.worker} key={check.name}><strong>{check.name.replaceAll("_", " ")}</strong><span className={check.passed ? styles.good : styles.bad}>{check.passed ? "Passed" : "Needs attention"}</span><small>{check.observed}</small></div>)}</div></>}
    </div>}
  </section>;
}
