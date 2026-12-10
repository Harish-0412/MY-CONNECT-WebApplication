"use client";

import { Bell, BellOff, BellRing, Inbox, MessageSquarePlus, Send } from "lucide-react";
import { useCallback, useEffect, useState, type FormEvent } from "react";
import {
  api,
  type DeliveryLog,
  type EmployeeSession,
  type FcmConfig,
  type NotificationItem,
  type NotificationRecipient,
  type Role,
} from "../lib/api";
import { fcmSupported, requestFcmToken } from "../lib/firebase";
import { roleLabels } from "../lib/workspace-labels";
import { Feedback, PageControls, usePanel } from "./management-panel";
import styles from "./notifications.module.css";

const statuses = ["pending", "delivered", "read", "acknowledged", "failed", "escalated"] as const;
const categories = ["message", "general", "crm", "privacy", "assignment", "schedule", "escalation"] as const;
const roleFilters: { value: "" | Role; label: string }[] = [
  { value: "", label: "All roles" },
  { value: "super_admin", label: "Super Admin" },
  { value: "branch_admin", label: "Branch Admin" },
  { value: "team_leader", label: "Team Leader" },
  { value: "employee", label: "Employee" },
];

type InboxTab = "inbox" | "sent" | "compose";

export default function Notifications({
  session,
  inboxSignal = 0,
  onUnreadChanged,
  onSessionExpired,
}: {
  session?: EmployeeSession;
  inboxSignal?: number;
  onUnreadChanged?: () => void;
  onSessionExpired: () => void;
}) {
  const [tab, setTab] = useState<InboxTab>("inbox");
  const [page, setPage] = useState(1);
  const [sentPage, setSentPage] = useState(1);
  const [status, setStatus] = useState("");
  const [category, setCategory] = useState("");
  const [search, setSearch] = useState("");
  const [sentSearch, setSentSearch] = useState("");
  const [selected, setSelected] = useState<string | null>(null);
  const [pushNotice, setPushNotice] = useState("");
  const [pushError, setPushError] = useState("");
  const [pushBusy, setPushBusy] = useState(false);
  const [browserPerm, setBrowserPerm] = useState<NotificationPermission | "unsupported">("default");

  const load = useCallback(() => api.notifications(page, status, category, search), [page, status, category, search]);
  const panel = usePanel(load, onSessionExpired);

  const loadSent = useCallback(() => api.notificationSent(sentPage, sentSearch), [sentPage, sentSearch]);
  const sentPanel = usePanel(loadSent, onSessionExpired);

  const unread = usePanel(useCallback(() => api.notificationUnreadCount(), []), onSessionExpired);
  const fcmPanel = usePanel(useCallback(() => api.fcmConfig(), []), onSessionExpired);

  useEffect(() => {
    void fcmSupported().then((supported) => {
      if (!supported) {
        setBrowserPerm("unsupported");
      } else if (typeof window !== "undefined" && "Notification" in window) {
        setBrowserPerm(Notification.permission);
      }
    });
  }, []);

  useEffect(() => {
    if (inboxSignal <= 0) return;
    panel.refresh();
    sentPanel.refresh();
    unread.refresh();
  }, [inboxSignal]); // eslint-disable-line react-hooks/exhaustive-deps

  function syncUnread() {
    unread.refresh();
    onUnreadChanged?.();
  }

  async function handleEnablePush() {
    setPushBusy(true);
    setPushError("");
    setPushNotice("");
    try {
      const cfg: FcmConfig = fcmPanel.data ?? (await api.fcmConfig());
      if (!cfg.enabled) {
        setPushError("Firebase Cloud Messaging is disabled in server configuration.");
        return;
      }
      const result = await requestFcmToken(cfg.vapid_key);
      if (typeof window !== "undefined" && "Notification" in window) {
        setBrowserPerm(Notification.permission);
      }
      if (!result.token) {
        setPushError(result.reason ?? "Could not enable push notifications.");
        return;
      }
      const registered = await api.registerFcmToken({
        token: result.token,
        platform: "web",
        device_label: typeof navigator !== "undefined" ? navigator.userAgent.slice(0, 80) : "Web browser",
      });
      setPushNotice(`Push notifications enabled (${registered.active_devices} active device${registered.active_devices === 1 ? "" : "s"}).`);
      fcmPanel.refresh();
    } catch (cause) {
      setPushError(cause instanceof Error ? cause.message : "Could not enable push notifications.");
    } finally {
      setPushBusy(false);
    }
  }

  async function handleDisablePush() {
    setPushBusy(true);
    setPushError("");
    setPushNotice("");
    try {
      const res = await api.unregisterFcmToken();
      setPushNotice(`Push notifications disabled on ${res.revoked} device${res.revoked === 1 ? "" : "s"}.`);
      fcmPanel.refresh();
    } catch (cause) {
      setPushError(cause instanceof Error ? cause.message : "Could not disable push notifications.");
    } finally {
      setPushBusy(false);
    }
  }

  async function handleMarkRead(id: string) {
    await panel.run(async () => {
      await api.notificationMarkRead(id);
      return null;
    }, "Marked as read.", syncUnread);
  }

  async function handleAcknowledge(id: string) {
    await panel.run(async () => {
      await api.notificationAcknowledge(id);
      return null;
    }, "Acknowledged.", syncUnread);
  }

  const fcm = fcmPanel.data;

  return (
    <section className={`directory ${styles.shell}`} aria-labelledby="notifications-title">
      <header className="section-actions">
        <h2 id="notifications-title">Notification &amp; message inbox</h2>
        <span className="badge">{unread.data?.unread_count ?? 0} unread</span>
      </header>

      <div className="management-body">
        <div className={styles.pushBanner}>
          <div className={styles.pushInfo}>
            <strong>
              {fcm?.active_devices ? <BellRing size={16} aria-hidden="true" /> : <Bell size={16} aria-hidden="true" />}
              Firebase Cloud Messaging (FCM)
            </strong>
            <small>
              {browserPerm === "unsupported"
                ? "Browser push is unavailable here; live in-app SSE notifications remain active."
                : fcm?.active_devices
                  ? `Active on ${fcm.active_devices} registered device${fcm.active_devices === 1 ? "" : "s"}${fcm.server_configured ? " · Server push delivery ready" : " · Configure FIREBASE_SERVICE_ACCOUNT_JSON on server for remote push"}`
                  : fcm && !fcm.vapid_configured
                    ? "Set FIREBASE_VAPID_KEY in the API environment to register browser push tokens; in-app inbox & live alerts work automatically."
                    : browserPerm === "denied"
                      ? "Browser notifications are blocked in site permissions."
                      : "Enable push alerts to receive messages and task notifications even when this tab is in the background."}
            </small>
          </div>
          <div className={styles.pushActions}>
            {browserPerm !== "unsupported" && (
              <button type="button" className="primary" disabled={pushBusy || browserPerm === "denied"} onClick={() => void handleEnablePush()}>
                {pushBusy ? "Enabling…" : fcm?.active_devices ? "Refresh device token" : "Enable push notifications"}
              </button>
            )}
            {Boolean(fcm?.active_devices) && (
              <button type="button" disabled={pushBusy} onClick={() => void handleDisablePush()}>
                <BellOff size={14} aria-hidden="true" /> Disable push
              </button>
            )}
          </div>
        </div>

        <Feedback error={pushError || panel.error || sentPanel.error} notice={pushNotice || panel.notice || sentPanel.notice} />

        <div className={styles.modeBar}>
          <div className={styles.modeTabs} role="tablist" aria-label="Inbox modes">
            <button type="button" role="tab" aria-selected={tab === "inbox"} onClick={() => setTab("inbox")}>
              <Inbox size={15} aria-hidden="true" /> Inbox ({panel.data?.meta.total ?? 0})
            </button>
            <button type="button" role="tab" aria-selected={tab === "sent"} onClick={() => setTab("sent")}>
              <Send size={15} aria-hidden="true" /> Sent ({sentPanel.data?.meta.total ?? 0})
            </button>
            <button type="button" role="tab" aria-selected={tab === "compose"} onClick={() => setTab("compose")}>
              <MessageSquarePlus size={15} aria-hidden="true" /> Message colleagues
            </button>
          </div>
        </div>

        {tab === "inbox" && (
          <>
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
                  {categories.map((c) => <option key={c} value={c}>{c === "message" ? "Direct message" : c}</option>)}
                </select>
              </label>
              <label>Search
                <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} placeholder="Title, body or sender..." />
              </label>
            </div>

            {panel.data?.data.length ? (
              <div className="table-scroll">
                <table>
                  <caption>Your notifications and messages</caption>
                  <thead>
                    <tr>
                      <th scope="col">Title</th>
                      <th scope="col">From</th>
                      <th scope="col">Category</th>
                      <th scope="col">Status</th>
                      <th scope="col">Received</th>
                      <th scope="col">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {panel.data.data.map((n) => (
                      <tr key={n.id} data-status={n.status}>
                        <td><strong>{n.title}</strong></td>
                        <td>
                          {n.sender_name ? (
                            <span>
                              {n.sender_name}
                              {n.sender_role && <> <small className={styles.roleTag}>{roleLabels[n.sender_role] ?? n.sender_role}</small></>}
                            </span>
                          ) : "System"}
                        </td>
                        <td>{n.category === "message" ? "Direct message" : n.category}</td>
                        <td><span className={`status-badge status-${n.status}`}>{n.status}</span></td>
                        <td><time dateTime={n.created_at}>{new Date(n.created_at).toLocaleString()}</time></td>
                        <td>
                          <button type="button" onClick={() => setSelected(n.id)}>View</button>
                          {n.status === "delivered" && <button type="button" onClick={() => void handleMarkRead(n.id)}>Mark read</button>}
                          {(n.status === "read" || n.status === "delivered") && <button type="button" onClick={() => void handleAcknowledge(n.id)}>Acknowledge</button>}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            ) : <p>No notifications or messages in this scope.</p>}

            {panel.data && <PageControls meta={panel.data.meta} change={setPage} label="Notification pages" />}
          </>
        )}

        {tab === "sent" && (
          <>
            <div className="section-actions">
              <label>Search sent
                <input value={sentSearch} onChange={(e) => { setSentSearch(e.target.value); setSentPage(1); }} placeholder="Subject, body or recipient..." />
              </label>
            </div>
            {sentPanel.data?.data.length ? (
              <div className="table-scroll">
                <table>
                  <caption>Messages you sent</caption>
                  <thead>
                    <tr>
                      <th scope="col">Subject</th>
                      <th scope="col">To</th>
                      <th scope="col">Status</th>
                      <th scope="col">Sent at</th>
                      <th scope="col">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {sentPanel.data.data.map((n) => (
                      <tr key={n.id}>
                        <td><strong>{n.title}</strong></td>
                        <td>
                          {n.recipient_name ?? n.recipient_employee_id}
                          {n.recipient_role && <> <small className={styles.roleTag}>{roleLabels[n.recipient_role] ?? n.recipient_role}</small></>}
                        </td>
                        <td><span className={`status-badge status-${n.status}`}>{n.status}</span></td>
                        <td><time dateTime={n.created_at}>{new Date(n.created_at).toLocaleString()}</time></td>
                        <td><button type="button" onClick={() => setSelected(n.id)}>Open thread</button></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            ) : <p>You have not sent any messages yet.</p>}
            {sentPanel.data && <PageControls meta={sentPanel.data.meta} change={setSentPage} label="Sent message pages" />}
          </>
        )}

        {tab === "compose" && (
          <MessageComposer
            onSessionExpired={onSessionExpired}
            onSent={() => {
              sentPanel.refresh();
              panel.refresh();
              syncUnread();
              setTab("sent");
            }}
          />
        )}

        {selected && (
          <NotificationDetail
            id={selected}
            currentEmployeeId={session?.employee_id}
            close={() => setSelected(null)}
            onSessionExpired={onSessionExpired}
            refresh={() => {
              panel.refresh();
              sentPanel.refresh();
              syncUnread();
            }}
          />
        )}
      </div>
    </section>
  );
}

function MessageComposer({
  onSessionExpired,
  onSent,
}: {
  onSessionExpired: () => void;
  onSent: () => void;
}) {
  const [roleFilter, setRoleFilter] = useState<"" | Role>("");
  const [query, setQuery] = useState("");
  const [selectedIds, setSelectedIds] = useState<string[]>([]);
  const [title, setTitle] = useState("");
  const [body, setBody] = useState("");
  const [sending, setSending] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const loadRecipients = useCallback(
    () => api.notificationRecipients({ role: roleFilter, q: query }),
    [roleFilter, query],
  );
  const recipientsPanel = usePanel(loadRecipients, onSessionExpired);
  const recipients: NotificationRecipient[] = recipientsPanel.data ?? [];

  function toggleRecipient(id: string) {
    setSelectedIds((current) => (current.includes(id) ? current.filter((item) => item !== id) : [...current, id]));
  }

  function selectAllVisible() {
    const visibleIds = recipients.map((r) => r.id);
    setSelectedIds((current) => Array.from(new Set([...current, ...visibleIds])).slice(0, 50));
  }

  async function handleSend(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selectedIds.length) {
      setError("Select at least one colleague to message.");
      return;
    }
    setSending(true);
    setError("");
    setNotice("");
    try {
      const result = await api.sendMessage({
        recipient_employee_ids: selectedIds,
        title: title.trim(),
        body: body.trim(),
      });
      setTitle("");
      setBody("");
      setSelectedIds([]);
      setNotice(
        `Sent to ${result.sent_count} colleague${result.sent_count === 1 ? "" : "s"} (Inbox delivered${result.fcm_dispatched ? ` · ${result.fcm_delivered}/${result.fcm_dispatched} FCM push` : ""}).`,
      );
      onSent();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Could not send message.");
    } finally {
      setSending(false);
    }
  }

  return (
    <div className={styles.composeGrid}>
      <div className={styles.card}>
        <h3>1. Choose colleagues (Super Admin, Branch Admins, Leaders &amp; Employees)</h3>
        <div className={styles.filters}>
          <label>Role
            <select value={roleFilter} onChange={(e) => setRoleFilter(e.target.value as "" | Role)}>
              {roleFilters.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
            </select>
          </label>
          <label>Search name, branch or team
            <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search colleagues..." />
          </label>
        </div>
        <div className="section-actions">
          <small>{selectedIds.length} selected (max 50)</small>
          <div className={styles.pushActions}>
            <button type="button" disabled={!recipients.length} onClick={selectAllVisible}>Select visible</button>
            {selectedIds.length > 0 && <button type="button" onClick={() => setSelectedIds([])}>Clear</button>}
          </div>
        </div>
        <Feedback error={recipientsPanel.error} notice="" />
        <div className={styles.recipientList} role="group" aria-label="Organization colleagues">
          {recipients.length ? recipients.map((person) => {
            const checked = selectedIds.includes(person.id);
            return (
              <label key={person.id} className={styles.recipientRow} data-selected={checked}>
                <span className={styles.recipientMain}>
                  <input type="checkbox" checked={checked} onChange={() => toggleRecipient(person.id)} />
                  <span className={styles.recipientMeta}>
                    <strong>{person.name}</strong>
                    <small>
                      {[person.branch_name ?? "Organization-wide", person.team_name, person.extension ? `Ext ${person.extension}` : null]
                        .filter(Boolean)
                        .join(" · ")}
                    </small>
                  </span>
                </span>
                <span className={styles.pushActions}>
                  <span className={styles.roleTag}>{roleLabels[person.role] ?? person.role}</span>
                  {person.fcm_ready && <span className={styles.fcmTag}>Push ready</span>}
                </span>
              </label>
            );
          }) : <p>No active colleagues match your filter.</p>}
        </div>
      </div>

      <form className={`${styles.card} ${styles.composeForm}`} onSubmit={(e) => void handleSend(e)}>
        <h3>2. Compose message</h3>
        <Feedback error={error} notice={notice} />
        <label>Subject
          <input value={title} onChange={(e) => setTitle(e.target.value)} maxLength={200} required placeholder="Brief subject or call update..." />
        </label>
        <label>Message
          <textarea value={body} onChange={(e) => setBody(e.target.value)} maxLength={4000} required placeholder="Write a message for the selected colleagues..." />
        </label>
        <div className="form-actions">
          <button type="submit" className="primary" disabled={sending || selectedIds.length === 0}>
            <Send size={14} aria-hidden="true" /> {sending ? "Sending…" : "Send message & notify"}
          </button>
        </div>
      </form>
    </div>
  );
}

function NotificationDetail({
  id,
  currentEmployeeId,
  close,
  onSessionExpired,
  refresh,
}: {
  id: string;
  currentEmployeeId?: string;
  close: () => void;
  onSessionExpired: () => void;
  refresh: () => void;
}) {
  const panel = usePanel(useCallback(() => api.notificationShow(id), [id]), onSessionExpired);
  const delivery = usePanel(useCallback(() => api.notificationDeliveryStatus(id), [id]), onSessionExpired);
  const [cancelReason, setCancelReason] = useState("");
  const [replyBody, setReplyBody] = useState("");
  const [replyBusy, setReplyBusy] = useState(false);

  const n: NotificationItem | null = panel.data;
  const threadKey = n?.thread_key ?? null;
  const threadPanel = usePanel(
    useCallback(async () => (threadKey ? api.notificationThread(threadKey) : []), [threadKey]),
    onSessionExpired,
  );

  async function handleCancel() {
    if (!cancelReason.trim()) return;
    await panel.run(async () => {
      await api.notificationCancel(id, cancelReason);
      return null;
    }, "Notification cancelled.", () => { refresh(); close(); });
  }

  async function handleReply(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!n || !replyBody.trim()) return;
    const replyTarget = n.sender_employee_id && n.sender_employee_id !== currentEmployeeId
      ? n.sender_employee_id
      : n.recipient_employee_id;
    if (!replyTarget || replyTarget === currentEmployeeId) return;

    setReplyBusy(true);
    try {
      await api.sendMessage({
        recipient_employee_ids: [replyTarget],
        title: n.title.startsWith("Re:") ? n.title : `Re: ${n.title}`,
        body: replyBody.trim(),
        reply_to_id: n.id,
        thread_key: n.thread_key ?? n.id,
      });
      setReplyBody("");
      threadPanel.refresh();
      delivery.refresh();
      refresh();
    } finally {
      setReplyBusy(false);
    }
  }

  const logs: DeliveryLog[] = delivery.data ?? [];
  const thread: NotificationItem[] = threadPanel.data ?? [];
  const canReply = Boolean(
    n && n.category === "message" && ((n.sender_employee_id && n.sender_employee_id !== currentEmployeeId) || n.recipient_employee_id !== currentEmployeeId),
  );

  return (
    <section aria-label="Notification detail" className="detail-panel">
      <div className="section-actions">
        <h3>{n?.title ?? "Notification"}</h3>
        <button type="button" onClick={close}>Close</button>
      </div>
      <Feedback error={panel.error || delivery.error || threadPanel.error} notice={panel.notice} />
      {n && (
        <>
          <div className="detail-grid">
            <div><strong>Category:</strong> {n.category === "message" ? "Direct message" : n.category}</div>
            <div><strong>Status:</strong> <span className={`status-badge status-${n.status}`}>{n.status}</span></div>
            {n.sender_name && <div><strong>From:</strong> {n.sender_name}{n.sender_role ? ` (${roleLabels[n.sender_role] ?? n.sender_role})` : ""}</div>}
            {n.recipient_name && <div><strong>To:</strong> {n.recipient_name}{n.recipient_role ? ` (${roleLabels[n.recipient_role] ?? n.recipient_role})` : ""}</div>}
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

          {thread.length > 0 && (
            <div>
              <h4>Conversation thread</h4>
              <div className={styles.threadList}>
                {thread.map((msg) => {
                  const isOwn = msg.sender_employee_id === currentEmployeeId;
                  return (
                    <article key={msg.id} className={styles.threadMessage} data-own={isOwn}>
                      <div className={styles.threadHeader}>
                        <strong>
                          {isOwn ? "You" : (msg.sender_name ?? "Colleague")}
                          {msg.sender_role && <> · {roleLabels[msg.sender_role] ?? msg.sender_role}</>}
                          {" → "}
                          {msg.recipient_employee_id === currentEmployeeId ? "You" : (msg.recipient_name ?? msg.recipient_employee_id)}
                        </strong>
                        <time dateTime={msg.created_at}>{new Date(msg.created_at).toLocaleString()}</time>
                      </div>
                      <p className={styles.threadBody}>{msg.body}</p>
                    </article>
                  );
                })}
              </div>
            </div>
          )}

          {canReply && (
            <form className={styles.replyForm} onSubmit={(e) => void handleReply(e)}>
              <label>Reply to thread
                <textarea
                  value={replyBody}
                  onChange={(e) => setReplyBody(e.target.value)}
                  maxLength={4000}
                  required
                  placeholder="Write a reply..."
                />
              </label>
              <div className="form-actions">
                <button type="submit" className="primary" disabled={replyBusy || !replyBody.trim()}>
                  {replyBusy ? "Sending…" : "Send reply"}
                </button>
              </div>
            </form>
          )}

          {logs.length > 0 && (
            <div>
              <h4>Delivery history</h4>
              <div className="table-scroll">
                <table>
                  <thead><tr><th>Attempt</th><th>Channel</th><th>Status</th><th>Time</th><th>Error</th></tr></thead>
                  <tbody>
                    {logs.map((log) => (
                      <tr key={log.id}>
                        <td>{log.attempt_number}</td>
                        <td>{log.channel}</td>
                        <td>{log.status}</td>
                        <td>{new Date(log.attempted_at).toLocaleString()}</td>
                        <td>{log.error_message ?? "—"}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          )}

          {(n.status === "pending" || n.status === "delivered") && (
            <div className="form-actions">
              <label>Cancel reason
                <input value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} placeholder="Reason for cancellation" />
              </label>
              <button type="button" disabled={!cancelReason.trim() || panel.busy} onClick={() => void handleCancel()}>Cancel notification</button>
            </div>
          )}
        </>
      )}
    </section>
  );
}
