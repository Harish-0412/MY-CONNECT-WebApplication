"use client";

import { Activity, Building2, Lock, PhoneIncoming, PhoneOutgoing, ShieldCheck, Users } from "lucide-react";
import { useCallback, useState, type FormEvent } from "react";
import {
  api,
  type AvailabilityOverview,
  type EmployeeAvailabilityStatus,
  type TelephonySettings,
} from "../lib/api";
import { Feedback, usePanel } from "./management-panel";
import styles from "./telephony.module.css";

const availabilityLabels: Record<EmployeeAvailabilityStatus, string> = {
  available: "Available",
  on_call: "On call",
  wrap_up: "Wrap-up",
  break: "Break",
  offline: "Offline",
};

function formatHeartbeat(iso: string | null): string {
  if (!iso) return "No heartbeat yet";
  const diffSec = Math.max(0, Math.round((Date.now() - Date.parse(iso)) / 1000));
  if (diffSec < 60) return `${diffSec}s ago`;
  const diffMin = Math.round(diffSec / 60);
  if (diffMin < 60) return `${diffMin}m ago`;
  return new Date(iso).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
}

export function TelephonyTrafficAndRoster({
  overview,
  busy,
  error,
  notice,
  isSupervisor,
  branchFilter,
  statusFilter,
  onBranchFilterChange,
  onStatusFilterChange,
  onStatusChange,
  onRefresh,
}: {
  overview: AvailabilityOverview | null;
  busy: boolean;
  error: string;
  notice: string;
  isSupervisor: boolean;
  branchFilter: string;
  statusFilter: string;
  onBranchFilterChange: (value: string) => void;
  onStatusFilterChange: (value: string) => void;
  onStatusChange: (status: "available" | "wrap_up" | "break" | "offline") => void;
  onRefresh: () => void;
}) {
  if (!overview) {
    return error ? <Feedback error={error} notice={notice} /> : null;
  }

  const { traffic, my_availability: mine, roster, snapshot } = overview;
  const maxConc = Math.max(1, traffic.account_max_concurrency);
  const inboundPct = Math.min(100, (traffic.active_inbound / maxConc) * 100);
  const outboundPct = Math.min(100 - inboundPct, (traffic.active_outbound / maxConc) * 100);
  const reservePct = Math.min(100, (traffic.reserved_inbound_headroom / maxConc) * 100);

  return (
    <>
      <section className={styles.trafficBanner} aria-labelledby="traffic-monitor-title">
        <div className={styles.panelHeader}>
          <div>
            <h3 id="traffic-monitor-title">Central dual-number &amp; live traffic control</h3>
            <p>
              Shared organization-wide trunk · snapshot cached ({snapshot.branch_count} branches, {snapshot.employee_count} active agents)
            </p>
          </div>
          <div className={styles.panelActions}>
            <span className={styles.presenceChip} title={mine.on_call ? "Automatically locked while on an active call" : "Your live presence"}>
              <span className={styles.presenceDot} data-status={mine.status} aria-hidden="true" />
              {mine.on_call ? (
                <span>Status: On call</span>
              ) : (
                <select
                  aria-label="My calling status"
                  className={styles.filterSelect}
                  value={mine.status === "on_call" ? "available" : mine.status}
                  disabled={busy}
                  onChange={(e) => onStatusChange(e.target.value as "available" | "wrap_up" | "break" | "offline")}
                  style={{ border: 0, background: "transparent", padding: 0, minHeight: 0 }}
                >
                  <option value="available">Status: Available</option>
                  <option value="wrap_up">Status: Wrap-up</option>
                  <option value="break">Status: Break</option>
                  <option value="offline">Status: Offline</option>
                </select>
              )}
            </span>
            <button type="button" className={styles.compactBtn} onClick={onRefresh} disabled={busy}>
              Refresh status
            </button>
          </div>
        </div>

        <Feedback error={error} notice={notice} />

        <div className={styles.dualNumbersRow}>
          <div className={styles.numberCard}>
            <small><PhoneIncoming size={12} aria-hidden="true" /> Central incoming ExoPhone</small>
            <strong>{traffic.incoming_number || "Not configured"}</strong>
            <span>Dedicated inbound routing trunk ({traffic.provider.toUpperCase()})</span>
          </div>
          <div className={styles.numberCard}>
            <small><PhoneOutgoing size={12} aria-hidden="true" /> Central outgoing Caller ID</small>
            <strong>{traffic.outgoing_number || "Not configured"}</strong>
            <span>Shared caller ID across all branches · 0 branch accounts</span>
          </div>
          <div className={styles.numberCard}>
            <small><Activity size={12} aria-hidden="true" /> Live concurrency headroom</small>
            <strong>{traffic.active_calls} / {traffic.account_max_concurrency} lines active</strong>
            <span>
              {traffic.outbound_slots_free} outbound free · {traffic.reserved_inbound_headroom} reserved for inbound
            </span>
          </div>
        </div>

        <div className={styles.meterWrap}>
          <div className={styles.meterHeader}>
            <span>Account channel utilization</span>
            <span>
              Inbound {traffic.active_inbound} · Outbound {traffic.active_outbound}/{traffic.outbound_ceiling} · {traffic.inbound_headroom_free} inbound slots open
            </span>
          </div>
          <div className={styles.meterTrack} role="progressbar" aria-valuenow={traffic.active_calls} aria-valuemin={0} aria-valuemax={traffic.account_max_concurrency}>
            <div className={styles.meterInbound} style={{ width: `${inboundPct}%` }} />
            <div className={styles.meterOutbound} style={{ width: `${outboundPct}%` }} />
            {reservePct > 0 && <div className={styles.meterReserve} style={{ width: `${reservePct}%` }} title="Reserved inbound headroom" />}
          </div>
          <div className={styles.meterLegend}>
            <span>Blue: Active inbound ({traffic.active_inbound})</span>
            <span>Green: Active outbound ({traffic.active_outbound})</span>
            <span>Striped right zone: Protected inbound headroom ({traffic.reserved_inbound_headroom} slots)</span>
          </div>
        </div>

        {traffic.branches.length > 0 && (
          <div className={styles.branchGrid} aria-label="Branch calling load">
            {traffic.branches.map((branch) => (
              <div key={branch.branch_id} className={styles.branchCard}>
                <div className={styles.branchCardTop}>
                  <strong><Building2 size={13} aria-hidden="true" /> {branch.branch_name}</strong>
                  <span className={styles.pill}>{branch.active_calls}/{branch.branch_max_concurrency} calls</span>
                </div>
                <div className={styles.branchCounts}>
                  <span>Available: {branch.available_agents}</span>
                  <span>On call: {branch.on_call_agents}</span>
                  <span>Wrap-up: {branch.wrap_up_agents}</span>
                  <span>Break/Off: {branch.break_agents + branch.offline_agents}</span>
                </div>
              </div>
            ))}
          </div>
        )}
      </section>

      {isSupervisor && (
        <section className={styles.panel} aria-labelledby="team-roster-title">
          <div className={styles.panelHeader}>
            <div>
              <h3 id="team-roster-title"><Users size={16} aria-hidden="true" /> Live team availability roster</h3>
              <p>Real-time agent readiness with 90s heartbeat freshness &amp; automatic On call enforcement.</p>
            </div>
            <div className={styles.panelActions}>
              <select
                aria-label="Filter roster by branch"
                className={styles.filterSelect}
                value={branchFilter}
                onChange={(e) => onBranchFilterChange(e.target.value)}
              >
                <option value="">All branches in scope</option>
                {traffic.branches.map((b) => (
                  <option key={b.branch_id} value={b.branch_id}>{b.branch_name}</option>
                ))}
              </select>
              <select
                aria-label="Filter roster by status"
                className={styles.filterSelect}
                value={statusFilter}
                onChange={(e) => onStatusFilterChange(e.target.value)}
              >
                <option value="">All statuses</option>
                <option value="available">Available</option>
                <option value="on_call">On call</option>
                <option value="wrap_up">Wrap-up</option>
                <option value="break">Break</option>
                <option value="offline">Offline</option>
              </select>
            </div>
          </div>

          <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Employee availability roster">
            <table>
              <thead>
                <tr>
                  <th scope="col">Agent</th>
                  <th scope="col">Branch &amp; team</th>
                  <th scope="col">Ext / Endpoint</th>
                  <th scope="col">Live status</th>
                  <th scope="col">Heartbeat</th>
                </tr>
              </thead>
              <tbody>
                {roster.length ? (
                  roster.map((member) => (
                    <tr key={member.employee_id}>
                      <td>
                        <strong>{member.name}</strong>
                        <div className={styles.fieldHint}>{member.role.replace("_", " ")}</div>
                      </td>
                      <td>{[member.branch_name, member.team_name].filter(Boolean).join(" · ") || "Central"}</td>
                      <td>
                        {member.extension ? `Ext ${member.extension}` : "No ext"}
                        {member.endpoint_configured ? " · Endpoint ready" : " · No endpoint"}
                      </td>
                      <td>
                        <span className={styles.presenceChip}>
                          <span className={styles.presenceDot} data-status={member.status} aria-hidden="true" />
                          {availabilityLabels[member.status]}
                          {member.stale && member.stored_status !== "offline" ? " (stale)" : ""}
                        </span>
                      </td>
                      <td>{formatHeartbeat(member.heartbeat_at)}</td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td colSpan={5}>No team members match the current branch/status filters.</td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </>
  );
}

export function CentralTelephonySettingsPanel({
  onSessionExpired,
  onSaved,
}: {
  onSessionExpired: () => void;
  onSaved: () => void;
}) {
  const loadSettings = useCallback(() => api.telephonySettings(), []);
  const panel = usePanel(loadSettings, onSessionExpired);
  const [draft, setDraft] = useState<{ revision: number; value: TelephonySettings } | null>(null);
  const [apiKey, setApiKey] = useState("");
  const [apiToken, setApiToken] = useState("");
  const [webhookSecret, setWebhookSecret] = useState("");
  const [reason, setReason] = useState("");

  const form = panel.data
    ? (draft && draft.revision === panel.data.revision ? draft.value : panel.data)
    : null;

  function setForm(next: TelephonySettings) {
    if (!panel.data) return;
    setDraft({ revision: panel.data.revision, value: next });
  }

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!form || !reason.trim()) return;
    void panel.run(async () => {
      const updated = await api.updateTelephonySettings({
        provider: form.provider,
        incoming_number: (form.incoming_number ?? "").trim(),
        outgoing_number: (form.outgoing_number ?? "").trim(),
        exotel_subdomain: (form.exotel_subdomain ?? "").trim() || "api.exotel.com",
        exotel_account_sid: form.exotel_account_sid?.trim() || null,
        exotel_api_key: apiKey.trim() || null,
        exotel_api_token: apiToken.trim() || null,
        webhook_secret: webhookSecret.trim() || null,
        allow_manual_dial: form.allow_manual_dial,
        account_max_concurrency: form.limits.account_max_concurrency,
        reserved_inbound_headroom: form.limits.reserved_inbound_headroom,
        branch_max_concurrency: form.limits.branch_max_concurrency,
        employee_per_minute: form.limits.employee_per_minute,
        employee_daily_calls: form.limits.employee_daily_calls,
        customer_daily_calls: form.limits.customer_daily_calls,
        organization_daily_calls: form.limits.organization_daily_calls,
        enforce_contact_windows: form.contact_windows.enforce,
        contact_window_start: form.contact_windows.start_hour,
        contact_window_end: form.contact_windows.end_hour,
        revision: form.revision,
        reason: reason.trim(),
      });
      setApiKey("");
      setApiToken("");
      setWebhookSecret("");
      setReason("");
      setDraft(null);
      onSaved();
      return updated;
    }, "Central telephony settings and traffic quotas saved.", () => {});
  }

  return (
    <section className={styles.panel} aria-labelledby="central-settings-title">
      <div className={styles.panelHeader}>
        <div>
          <h3 id="central-settings-title"><ShieldCheck size={16} aria-hidden="true" /> Super Admin: Central telephony &amp; traffic quotas</h3>
          <p>Single organization telephony trunk with two central virtual numbers and live capacity controls.</p>
        </div>
        {form && (
          <span className={styles.pill}>
            Rev {form.revision} · Credentials: {form.exotel_credentials_source}
          </span>
        )}
      </div>

      <div className={styles.settingsRuleBanner}>
        <span>
          <Lock size={13} aria-hidden="true" /> Rules enforced: 1 central provider account · 2 distinct numbers (1 Incoming + 1 Outgoing) · 0 branch accounts.
        </span>
      </div>

      <Feedback error={panel.error} notice={panel.notice} />

      {form && (
        <form className={styles.form} onSubmit={handleSubmit}>
          <div className={styles.settingsGrid}>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Telephony provider</span>
              <select
                className={styles.select}
                value={form.provider}
                onChange={(e) => setForm({ ...form, provider: e.target.value as "fake" | "exotel" })}
              >
                <option value="exotel">Exotel (live cloud telephony)</option>
                <option value="fake">Fake (local test simulator)</option>
              </select>
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Incoming virtual number (ExoPhone)</span>
              <input
                className={styles.input}
                type="text"
                required
                value={form.incoming_number ?? ""}
                onChange={(e) => setForm({ ...form, incoming_number: e.target.value })}
                placeholder="+918040000002"
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Outgoing caller ID (ExoPhone)</span>
              <input
                className={styles.input}
                type="text"
                required
                value={form.outgoing_number ?? ""}
                onChange={(e) => setForm({ ...form, outgoing_number: e.target.value })}
                placeholder="+918040000001"
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Account max concurrency</span>
              <input
                className={styles.input}
                type="number"
                min={1}
                max={500}
                value={form.limits.account_max_concurrency}
                onChange={(e) => setForm({ ...form, limits: { ...form.limits, account_max_concurrency: Number(e.target.value) || 1 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Reserved inbound headroom</span>
              <input
                className={styles.input}
                type="number"
                min={0}
                max={Math.max(0, form.limits.account_max_concurrency - 1)}
                value={form.limits.reserved_inbound_headroom}
                onChange={(e) => setForm({ ...form, limits: { ...form.limits, reserved_inbound_headroom: Number(e.target.value) || 0 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Branch max concurrency</span>
              <input
                className={styles.input}
                type="number"
                min={1}
                max={form.limits.account_max_concurrency}
                value={form.limits.branch_max_concurrency}
                onChange={(e) => setForm({ ...form, limits: { ...form.limits, branch_max_concurrency: Number(e.target.value) || 1 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Employee daily calls cap</span>
              <input
                className={styles.input}
                type="number"
                min={1}
                max={5000}
                value={form.limits.employee_daily_calls}
                onChange={(e) => setForm({ ...form, limits: { ...form.limits, employee_daily_calls: Number(e.target.value) || 1 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Customer daily calls cap</span>
              <input
                className={styles.input}
                type="number"
                min={1}
                max={100}
                value={form.limits.customer_daily_calls}
                onChange={(e) => setForm({ ...form, limits: { ...form.limits, customer_daily_calls: Number(e.target.value) || 1 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Employee dials / minute</span>
              <input
                className={styles.input}
                type="number"
                min={1}
                max={60}
                value={form.limits.employee_per_minute}
                onChange={(e) => setForm({ ...form, limits: { ...form.limits, employee_per_minute: Number(e.target.value) || 1 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Organization daily cap</span>
              <input
                className={styles.input}
                type="number"
                min={1}
                max={500000}
                value={form.limits.organization_daily_calls}
                onChange={(e) => setForm({ ...form, limits: { ...form.limits, organization_daily_calls: Number(e.target.value) || 1 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Calling window start (hour)</span>
              <input
                className={styles.input}
                type="number"
                min={0}
                max={23}
                value={form.contact_windows.start_hour}
                onChange={(e) => setForm({ ...form, contact_windows: { ...form.contact_windows, start_hour: Number(e.target.value) || 0 } })}
              />
            </label>

            <label className={styles.field}>
              <span className={styles.fieldLabel}>Calling window end (hour)</span>
              <input
                className={styles.input}
                type="number"
                min={1}
                max={24}
                value={form.contact_windows.end_hour}
                onChange={(e) => setForm({ ...form, contact_windows: { ...form.contact_windows, end_hour: Number(e.target.value) || 24 } })}
              />
            </label>
          </div>

          <div className={styles.twoCol}>
            <label className={styles.checkboxLabel}>
              <input
                type="checkbox"
                checked={form.contact_windows.enforce}
                onChange={(e) => setForm({ ...form, contact_windows: { ...form.contact_windows, enforce: e.target.checked } })}
              />
              Enforce business contact hours ({form.contact_windows.start_hour}:00–{form.contact_windows.end_hour}:00)
            </label>
            <label className={styles.checkboxLabel}>
              <input
                type="checkbox"
                checked={form.allow_manual_dial}
                onChange={(e) => setForm({ ...form, allow_manual_dial: e.target.checked })}
              />
              Allow manual outbound dialing alongside lead dialing
            </label>
          </div>

          <div className={styles.settingsGrid}>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Exotel subdomain</span>
              <input
                className={styles.input}
                type="text"
                value={form.exotel_subdomain ?? ""}
                onChange={(e) => setForm({ ...form, exotel_subdomain: e.target.value })}
                placeholder="api.exotel.com"
              />
            </label>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Exotel Account SID (optional override)</span>
              <input
                className={styles.input}
                type="text"
                value={form.exotel_account_sid ?? ""}
                onChange={(e) => setForm({ ...form, exotel_account_sid: e.target.value || null })}
                placeholder="Uses environment config if blank"
              />
            </label>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Exotel API Key (write-only override)</span>
              <input
                className={styles.input}
                type="password"
                autoComplete="off"
                value={apiKey}
                onChange={(e) => setApiKey(e.target.value)}
                placeholder="Leave blank to keep current"
              />
            </label>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Exotel API Token (write-only override)</span>
              <input
                className={styles.input}
                type="password"
                autoComplete="off"
                value={apiToken}
                onChange={(e) => setApiToken(e.target.value)}
                placeholder="Leave blank to keep current"
              />
            </label>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Webhook HMAC secret (write-only override)</span>
              <input
                className={styles.input}
                type="password"
                autoComplete="off"
                value={webhookSecret}
                onChange={(e) => setWebhookSecret(e.target.value)}
                placeholder={form.webhook_secret_configured ? "Configured — leave blank to keep" : "Optional HMAC secret"}
              />
            </label>
          </div>

          <div className={styles.auditRow}>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Privileged audit reason</span>
              <input
                className={styles.input}
                type="text"
                required
                minLength={3}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                placeholder="e.g., Updated inbound headroom for peak shift"
              />
            </label>
            <button type="submit" className={styles.primaryBtn} disabled={panel.busy || reason.trim().length < 3}>
              {panel.busy ? "Saving…" : "Save central settings"}
            </button>
          </div>
        </form>
      )}
    </section>
  );
}
