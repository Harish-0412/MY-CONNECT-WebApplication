"use client";

import { useCallback, useState } from "react";
import { api, type NotificationItem, type DeliveryLog } from "../lib/api";
import { Feedback, PageControls, usePanel } from "./management-panel";

const statuses = ["pending", "delivered", "read", "acknowledged", "failed", "escalated"] as const;
const categories = ["general", "crm", "privacy", "assignment", "schedule", "escalation"] as const;

export default function Notifications({ onSessionExpired }: { onSessionExpired: () => void }) {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("");
  const [category, setCategory] = useState("");
  const [search, setSearch] = useState("");
  const [selected, setSelected] = useState<string | null>(null);

  const load = useCallback(() => api.notifications(page, status, category, search), [page, status, category, search]);
  const panel = usePanel(load, onSessionExpired);

  const unread = usePanel(() => api.notificationUnreadCount(), onSessionExpired);

  async function handleMarkRead(id: string) {
    await panel.run(async () => {
      await api.notificationMarkRead(id);
      return null;
    }, "Marked as read.", () => { unread.refresh(); });
  }

  async function handleAcknowledge(id: string) {
    await panel.run(async () => {
      await api.notificationAcknowledge(id);
      return null;
    }, "Acknowledged.", () => { unread.refresh(); });
  }

  return <section className="directory" aria-labelledby="notifications-title">
    <header className="section-actions">
      <h2 id="notifications-title">Notification inbox</h2>
      <span className="badge">{unread.data?.unread_count ?? 0} unread</span>
    </header>
    <div className="management-body">
      <Feedback error={panel.error} notice={panel.notice} />
      <div className="section-actions">
        <label>Status
          <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
            <option value="">All</option>
            {statuses.map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
        </label>
        <label>Category
          <select value={category} onChange={(e) => { setCategory(e.target.value); setPage(1); }}>
            <option value="">All</option>
            {categories.map((c) => <option key={c} value={c}>{c}</option>)}
          </select>
        </label>
        <label>Search
          <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} placeholder="Title or body..." />
        </label>
      </div>

      {panel.data?.data.length ? <div className="table-scroll"><table>
        <caption>Your notifications</caption>
        <thead><tr>
          <th scope="col">Title</th>
          <th scope="col">Category</th>
          <th scope="col">Status</th>
          <th scope="col">Received</th>
          <th scope="col">Retries</th>
          <th scope="col">Actions</th>
        </tr></thead>
        <tbody>{panel.data.data.map((n) => (
          <tr key={n.id} data-status={n.status}>
            <td><strong>{n.title}</strong></td>
            <td>{n.category}</td>
            <td><span className={`status-badge status-${n.status}`}>{n.status}</span></td>
            <td><time dateTime={n.created_at}>{new Date(n.created_at).toLocaleString()}</time></td>
            <td>{n.retry_attempts}/{n.max_retries}</td>
            <td>
              <button type="button" onClick={() => setSelected(n.id)}>View</button>
              {n.status === "delivered" && <button type="button" onClick={() => void handleMarkRead(n.id)}>Mark read</button>}
              {(n.status === "read" || n.status === "delivered") && <button type="button" onClick={() => void handleAcknowledge(n.id)}>Acknowledge</button>}
            </td>
          </tr>
        ))}</tbody>
      </table></div> : <p>No notifications in this scope.</p>}

      {panel.data && <PageControls meta={panel.data.meta} change={setPage} label="Notification pages" />}
      {selected && <NotificationDetail id={selected} close={() => setSelected(null)} onSessionExpired={onSessionExpired} refresh={panel.refresh} />}
    </div>
  </section>;
}

function NotificationDetail({ id, close, onSessionExpired, refresh }: {
  id: string;
  close: () => void;
  onSessionExpired: () => void;
  refresh: () => void;
}) {
  const panel = usePanel(useCallback(() => api.notificationShow(id), [id]), onSessionExpired);
  const delivery = usePanel(useCallback(() => api.notificationDeliveryStatus(id), [id]), onSessionExpired);
  const [cancelReason, setCancelReason] = useState("");

  async function handleCancel() {
    if (!cancelReason.trim()) return;
    await panel.run(async () => {
      await api.notificationCancel(id, cancelReason);
      return null;
    }, "Notification cancelled.", () => { refresh(); close(); });
  }

  const n: NotificationItem | null = panel.data;
  const logs: DeliveryLog[] = delivery.data ?? [];

  return <section aria-label="Notification detail" className="detail-panel">
    <div className="section-actions">
      <h3>{n?.title ?? "Notification"}</h3>
      <button type="button" onClick={close}>Close</button>
    </div>
    <Feedback error={panel.error || delivery.error} notice={panel.notice} />
    {n && <>
      <div className="detail-grid">
        <div><strong>Category:</strong> {n.category}</div>
        <div><strong>Status:</strong> <span className={`status-badge status-${n.status}`}>{n.status}</span></div>
        <div><strong>Received:</strong> {new Date(n.created_at).toLocaleString()}</div>
        {n.delivered_at && <div><strong>Delivered:</strong> {new Date(n.delivered_at).toLocaleString()}</div>}
        {n.read_at && <div><strong>Read:</strong> {new Date(n.read_at).toLocaleString()}</div>}
        {n.acknowledged_at && <div><strong>Acknowledged:</strong> {new Date(n.acknowledged_at).toLocaleString()}</div>}
        {n.expires_at && <div><strong>Expires:</strong> {new Date(n.expires_at).toLocaleString()}</div>}
        <div><strong>Retries:</strong> {n.retry_attempts} of {n.max_retries}</div>
        {n.next_retry_at && <div><strong>Next retry:</strong> {new Date(n.next_retry_at).toLocaleString()}</div>}
      </div>
      <p className="notification-body">{n.body}</p>
      {n.action_url && <p><a href={n.action_url}>Open related item</a></p>}

      {logs.length > 0 && <div>
        <h4>Delivery history</h4>
        <div className="table-scroll"><table>
          <thead><tr><th>Attempt</th><th>Channel</th><th>Status</th><th>Time</th><th>Error</th></tr></thead>
          <tbody>{logs.map((log) => <tr key={log.id}>
            <td>{log.attempt_number}</td>
            <td>{log.channel}</td>
            <td>{log.status}</td>
            <td>{new Date(log.attempted_at).toLocaleString()}</td>
            <td>{log.error_message ?? "—"}</td>
          </tr>)}</tbody>
        </table></div>
      </div>}

      {(n.status === "pending" || n.status === "delivered") && <div className="form-actions">
        <label>Cancel reason
          <input value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} placeholder="Reason for cancellation" />
        </label>
        <button type="button" disabled={!cancelReason.trim() || panel.busy} onClick={() => void handleCancel()}>Cancel notification</button>
      </div>}
    </>}
  </section>;
}
