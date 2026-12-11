"use client";

import { Activity, CheckCircle2, Clock, PhoneCall, PhoneForwarded, RefreshCw, ShieldAlert, Smartphone, Trash2, XCircle } from "lucide-react";
import { useCallback, useEffect, useState, type FormEvent } from "react";
import {
  api,
  type AvailabilityMember,
  type CallDispositionItem,
  type CallSession,
  type CallSessionDetail,
  type CrmEffectiveCatalog,
  type EmployeeSession,
} from "../lib/api";
import { Feedback, PageControls, usePanel } from "./management-panel";
import { CentralTelephonySettingsPanel, TelephonyTrafficAndRoster } from "./telephony-operations";
import styles from "./telephony.module.css";

const stateLabels: Record<CallSession["state"], string> = {
  requested: "Requested",
  ringing: "Ringing",
  connected: "Connected",
  terminal: "Ended",
};

const statePillClass: Record<CallSession["state"], string> = {
  requested: styles.pillRequested,
  ringing: styles.pillRinging,
  connected: styles.pillConnected,
  terminal: styles.pillTerminal,
};

const outcomeLabels: Record<string, string> = {
  completed: "Answered",
  busy: "Busy",
  no_answer: "No answer",
  failed: "Failed",
  missed: "Missed",
  cancelled: "Cancelled",
  uncertain: "Uncertain",
};

const oneTapOutcomes = new Set(["no_answer", "busy", "failed", "cancelled", "missed"]);

export default function TelephonyWorkspace({
  session,
  focus = "full",
  initialLeadId = "",
  initialTaskId = "",
  initialCallId = "",
  availabilitySignal = 0,
  onAvailabilityUpdated,
  onSessionExpired,
}: {
  session: EmployeeSession;
  focus?: "full" | "callbacks" | "calls";
  initialLeadId?: string;
  initialTaskId?: string;
  initialCallId?: string;
  availabilitySignal?: number;
  onAvailabilityUpdated?: (member: AvailabilityMember) => void;
  onSessionExpired: () => void;
}) {
  const [page, setPage] = useState(1);
  const [stateFilter, setStateFilter] = useState("");
  const [selectedId, setSelectedId] = useState<string | null>(initialCallId || null);
  const [simulationEnabled, setSimulationEnabled] = useState(false);
  const [providerName, setProviderName] = useState("fake");
  const [requestId, setRequestId] = useState(() => crypto.randomUUID());
  const [dispRequestId, setDispRequestId] = useState(() => crypto.randomUUID());
  const [dialMode, setDialMode] = useState<"lead" | "number">("lead");
  const [leadId, setLeadId] = useState(initialLeadId);
  const [destination, setDestination] = useState("");
  const [country, setCountry] = useState("IN");
  const [purpose, setPurpose] = useState<"lead_follow_up" | "callback">("lead_follow_up");
  const [editingEndpoint, setEditingEndpoint] = useState(false);
  const [endpointInput, setEndpointInput] = useState("");
  const [endpointCountry, setEndpointCountry] = useState("IN");
  const [catalog, setCatalog] = useState<CrmEffectiveCatalog | null>(null);
  const [catalogItemId, setCatalogItemId] = useState("");
  const [outcomeLabel, setOutcomeLabel] = useState("Connected - Follow up");
  const [stageId, setStageId] = useState("");
  const [dispositionNotes, setDispositionNotes] = useState("");
  const [followUpAt, setFollowUpAt] = useState("");
  const [includeCompletedDispositions, setIncludeCompletedDispositions] = useState(false);
  const [resolvingItem, setResolvingItem] = useState<CallDispositionItem | null>(null);
  const [supervisorReason, setSupervisorReason] = useState("");
  const [supervisorOutcome, setSupervisorOutcome] = useState("");
  const [supervisorNotes, setSupervisorNotes] = useState("");
  const [taskStatusFilter, setTaskStatusFilter] = useState("");
  const [rosterBranchFilter, setRosterBranchFilter] = useState("");
  const [rosterStatusFilter, setRosterStatusFilter] = useState("");

  const isAdmin = session.permissions.includes("governance.manage");
  const isSupervisor = session.role !== "employee";
  const canCall = session.permissions.includes("telephony.call");
  const canResolveOthers = session.permissions.includes("telephony.dispositions.resolve");
  const canManageTasks = session.permissions.includes("telephony.tasks.manage");

  const loadContext = useCallback(() => api.telephonyAdmissionContext(), []);
  const contextPanel = usePanel(loadContext, onSessionExpired);

  const loadCalls = useCallback(() => api.calls(page, stateFilter), [page, stateFilter]);
  const listPanel = usePanel(loadCalls, onSessionExpired);

  const loadDetail = useCallback(async (): Promise<CallSessionDetail | null> => {
    const target = selectedId ?? listPanel.data?.meta.active_call_id ?? listPanel.data?.data[0]?.id ?? null;
    if (!target) return null;
    return api.call(target);
  }, [selectedId, listPanel.data]);
  const detailPanel = usePanel(loadDetail, onSessionExpired);

  const loadDispositions = useCallback(
    () => api.pendingDispositions(1, includeCompletedDispositions),
    [includeCompletedDispositions],
  );
  const dispositionsPanel = usePanel(loadDispositions, onSessionExpired);

  const loadTasks = useCallback(() => api.telephonyTasks(1, taskStatusFilter), [taskStatusFilter]);
  const tasksPanel = usePanel(loadTasks, onSessionExpired);

  useEffect(() => {
    if (!initialTaskId || !tasksPanel.data) return;
    document.getElementById(`callback-${initialTaskId}`)?.scrollIntoView({ behavior: "smooth", block: "center" });
  }, [initialTaskId, tasksPanel.data]);

  const loadInbox = useCallback(async () => (isAdmin ? api.telephonyInbox(1) : null), [isAdmin]);
  const inboxPanel = usePanel(loadInbox, onSessionExpired);

  const loadAvailability = useCallback(
    () => api.telephonyAvailability({
      branch_id: rosterBranchFilter || undefined,
      status: rosterStatusFilter || undefined,
    }),
    [rosterBranchFilter, rosterStatusFilter],
  );
  const availabilityPanel = usePanel(loadAvailability, onSessionExpired);

  useEffect(() => {
    if (availabilitySignal > 0) availabilityPanel.refresh();
  }, [availabilitySignal]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    let active = true;
    void api.capabilities().then((caps) => {
      if (!active) return;
      setSimulationEnabled(caps.telephony_simulation);
      setProviderName(caps.telephony_provider);
    }).catch(() => { /* Keep safe defaults. */ });
    return () => { active = false; };
  }, []);

  const activeCall = detailPanel.data;
  const activeBranchId = activeCall?.branch_id ?? session.scope.branch_id;
  useEffect(() => {
    if (!activeBranchId) return;
    let current = true;
    void api.crmCatalog(activeBranchId).then((loaded) => {
      if (current) setCatalog(loaded);
    }).catch(() => { /* Catalog remains optional when empty. */ });
    return () => { current = false; };
  }, [activeBranchId]);

  const activeState = activeCall?.state;
  const activeId = activeCall?.id;
  useEffect(() => {
    if (!activeCall || activeState === "terminal") return;
    const timer = setInterval(() => {
      detailPanel.refresh();
      listPanel.refresh();
      contextPanel.refresh();
    }, 3000);
    return () => clearInterval(timer);
  }, [activeCall, activeState, detailPanel, listPanel, contextPanel]);

  useEffect(() => {
    if (!activeId || activeState !== "terminal") return;
    contextPanel.refresh();
    listPanel.refresh();
    dispositionsPanel.refresh();
    availabilityPanel.refresh();
  }, [activeId, activeState]); // eslint-disable-line react-hooks/exhaustive-deps

  function refreshAll() {
    contextPanel.refresh();
    listPanel.refresh();
    detailPanel.refresh();
    dispositionsPanel.refresh();
    tasksPanel.refresh();
    inboxPanel.refresh();
    availabilityPanel.refresh();
  }

  function changeMyStatus(status: "available" | "wrap_up" | "break" | "offline") {
    void availabilityPanel.run(async () => {
      const updated = await api.updateTelephonyAvailability({ status });
      onAvailabilityUpdated?.(updated);
      return api.telephonyAvailability({
        branch_id: rosterBranchFilter || undefined,
        status: rosterStatusFilter || undefined,
      });
    }, `Presence set to ${status.replace("_", " ")}.`, () => {});
  }

  function saveEndpoint(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!endpointInput.trim()) return;
    void contextPanel.run(async () => {
      const updated = await api.updateTelephonyEndpoint({
        endpoint: endpointInput.trim(),
        country: endpointCountry.trim().toUpperCase() || "IN",
      });
      setEndpointInput("");
      setEditingEndpoint(false);
      return updated;
    }, "Calling endpoint saved.", () => {});
  }

  function startCall(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const trimmedLead = dialMode === "lead" ? leadId.trim() : "";
    const trimmedDestination = dialMode === "number" ? destination.trim() : "";
    if (!trimmedLead && !trimmedDestination) return;

    void listPanel.run(async () => {
      const result = await api.initiateCall({
        request_id: requestId,
        lead_id: trimmedLead || null,
        destination: trimmedLead ? null : trimmedDestination,
        country: trimmedLead ? null : (country.trim().toUpperCase() || "IN"),
        purpose: trimmedLead ? purpose : "manual",
      });
      setSelectedId(result.data.id);
      setRequestId(crypto.randomUUID());
      refreshAll();
      return result;
    }, "Call session created.", () => {});
  }

  function simulate(type: "ringing" | "answered" | "terminal" | "missed", terminalOutcome?: "completed" | "no_answer" | "busy") {
    if (!activeCall) return;
    void detailPanel.run(async () => {
      const result = await api.simulateCallEvent(activeCall.id, {
        type,
        terminal_outcome: terminalOutcome ?? null,
        duration_seconds: type === "terminal" ? 45 : null,
      });
      refreshAll();
      return result;
    }, `Simulated ${type} event processed.`, () => {});
  }

  function saveDisposition(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!activeCall) return;
    if (!catalogItemId && !outcomeLabel.trim()) return;
    void detailPanel.run(async () => {
      const result = await api.resolveCallDisposition(activeCall.id, {
        request_id: dispRequestId,
        one_tap: false,
        catalog_item_id: catalogItemId || null,
        outcome_label: catalogItemId ? null : outcomeLabel.trim(),
        stage_id: stageId || null,
        notes: dispositionNotes.trim() || null,
        follow_up_at: followUpAt ? new Date(followUpAt).toISOString() : null,
      });
      setDispositionNotes("");
      setFollowUpAt("");
      setStageId("");
      setDispRequestId(crypto.randomUUID());
      refreshAll();
      return result;
    }, "Disposition saved.", () => {});
  }

  function confirmOneTap(createRetryTask: boolean) {
    if (!activeCall) return;
    void detailPanel.run(async () => {
      const result = await api.resolveCallDisposition(activeCall.id, {
        request_id: dispRequestId,
        one_tap: true,
        create_retry_task: createRetryTask,
      });
      setDispRequestId(crypto.randomUUID());
      refreshAll();
      return result;
    }, createRetryTask ? "Outcome confirmed and retry callback scheduled." : "One-tap outcome confirmed.", () => {});
  }

  function submitSupervisorAction(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!resolvingItem || !supervisorReason.trim() || !supervisorOutcome.trim()) return;
    void dispositionsPanel.run(async () => {
      if (resolvingItem.status === "completed") {
        await api.correctDisposition(resolvingItem.id, {
          request_id: crypto.randomUUID(),
          outcome_label: supervisorOutcome.trim(),
          notes: supervisorNotes.trim() || null,
          reason: supervisorReason.trim(),
        });
      } else {
        await api.resolveCallDisposition(resolvingItem.call_session_id, {
          request_id: crypto.randomUUID(),
          outcome_label: supervisorOutcome.trim(),
          notes: supervisorNotes.trim() || null,
          reason: supervisorReason.trim(),
        });
      }
      setResolvingItem(null);
      setSupervisorReason("");
      setSupervisorOutcome("");
      setSupervisorNotes("");
      refreshAll();
    }, resolvingItem.status === "completed" ? "Correction appended with audit log." : "Pending disposition resolved.", () => {});
  }

  function runReconcile() {
    void inboxPanel.run(async () => {
      const summary = await api.reconcileCalls();
      refreshAll();
      return summary;
    }, "Stale call reconciliation finished.", () => {});
  }

  function updateTaskStatus(taskId: string, status: "completed" | "escalated" | "cancelled") {
    void tasksPanel.run(async () => {
      await api.updateTelephonyTask(taskId, { status });
      refreshAll();
    }, `Task marked ${status}.`, () => {});
  }

  function callbackFromTask(taskId: string) {
    void tasksPanel.run(async () => {
      const result = await api.placeTaskCallback(taskId, crypto.randomUUID());
      setSelectedId(result.data.id);
      refreshAll();
      return result;
    }, "Callback initiated.", () => {});
  }

  function abortCallSession(callId: string) {
    void detailPanel.run(async () => {
      const updated = await api.abortCall(callId);
      setSelectedId(updated.id);
      refreshAll();
      return updated;
    }, "Call aborted and outbound lock released.", () => {});
  }

  function deleteCallSession(callId: string) {
    void listPanel.run(async () => {
      await api.deleteCall(callId);
      if (selectedId === callId) {
        setSelectedId(null);
      }
      refreshAll();
    }, "Unaccepted call attempt deleted.", () => {});
  }

  const admission = contextPanel.data;
  const rawActiveCallId = admission?.active_call_id ?? listPanel.data?.meta.active_call_id ?? null;
  const activeCallId = activeCall && rawActiveCallId === activeCall.id && activeCall.state === "terminal"
    ? null
    : rawActiveCallId;
  const pendingFromDetail = activeCall?.state === "terminal" && activeCall.disposition?.status === "pending" ? 1 : 0;
  const pendingDispositions = Math.max(
    admission?.pending_dispositions ?? listPanel.data?.meta.pending_dispositions ?? 0,
    pendingFromDetail,
  );
  const endpointMissing = admission !== null && admission.endpoint_configured === false;
  const endpointIsCallerId = admission !== null && Boolean(admission.endpoint_is_caller_id);
  const callerIdDisplay = admission?.public_caller_id ?? "ExoPhone";
  const quotaBlocked = admission !== null && (
    Boolean(activeCallId)
    || pendingDispositions > 0
    || admission.employee_daily_used >= admission.employee_daily_limit
    || admission.account_active_outbound >= admission.account_outbound_capacity
  );
  const dialBlocked = quotaBlocked || endpointMissing || endpointIsCallerId;
  const dispositionCatalogItems = catalog?.items.filter((item) => item.kind === "disposition") ?? [];
  const stageCatalogItems = catalog?.items.filter((item) => item.kind === "stage") ?? [];
  const showEndpointForm = editingEndpoint || endpointMissing || endpointIsCallerId;

  const showDialerAndMetrics = focus === "full";
  const showCallbacks = focus === "full" || focus === "callbacks";
  const showCalls = focus === "full" || focus === "calls";
  const showLiveMonitor = focus === "full" || focus === "calls" || Boolean(activeCall);
  const headingText = focus === "callbacks"
    ? (session.role === "employee" ? "My callbacks" : "Team callbacks")
    : focus === "calls"
      ? "Recent calls"
      : (session.role === "team_leader" ? "Team calls" : "Calling workspace");
  const subtitleText = focus === "callbacks"
    ? (session.role === "employee" ? "Follow-up and missed-call callbacks assigned to you." : "Callbacks and follow-ups across your scope.")
    : focus === "calls"
      ? "Review completed call sessions, live legs, and pending call outcomes."
      : "Place bridged outbound calls, log dispositions, and manage follow-up callbacks.";

  return (
    <section className={styles.workspace} aria-labelledby="telephony-title">
      <header className={styles.topBar}>
        <div className={styles.titleGroup}>
          <h2 id="telephony-title">{headingText}</h2>
          <p>{subtitleText}</p>
        </div>
        <div className={styles.topActions}>
          <div className={styles.segmented} role="navigation" aria-label="Calling sections">
            <a href="#telephony" aria-current={focus === "full" ? "page" : undefined}>All calling</a>
            <a href="#telephony/callbacks" aria-current={focus === "callbacks" ? "page" : undefined}>Callbacks</a>
            <a href="#telephony/calls" aria-current={focus === "calls" ? "page" : undefined}>Recent calls</a>
          </div>
          <span className={styles.providerBadge}>
            <span className={styles.providerDot} aria-hidden="true" />
            {(admission?.provider ?? providerName).toUpperCase()}
            {admission ? ` · ${admission.timezone}` : ""}
          </span>
          <button type="button" className={styles.secondaryBtn} onClick={refreshAll}>
            <RefreshCw size={15} aria-hidden="true" />
            Refresh
          </button>
        </div>
      </header>

      <Feedback
        error={listPanel.error || detailPanel.error || contextPanel.error}
        notice={listPanel.notice || detailPanel.notice || contextPanel.notice}
      />

      {showDialerAndMetrics && admission && (
        <dl className={styles.metrics} aria-label="Calling availability">
          <div className={`${styles.metric} ${styles.metricAccent}`}>
            <div className={styles.metricTop}>
              <dt>Daily dials</dt>
              <span className={styles.metricIcon} aria-hidden="true"><PhoneCall size={14} /></span>
            </div>
            <dd>{admission.employee_daily_used} / {admission.employee_daily_limit}</dd>
            <p className={styles.metricHint}>Today in {admission.timezone}</p>
          </div>

          <div className={styles.metric}>
            <div className={styles.metricTop}>
              <dt>Outbound slots</dt>
              <span className={styles.metricIcon} aria-hidden="true"><Activity size={14} /></span>
            </div>
            <dd>{admission.account_active_outbound} / {admission.account_outbound_capacity}</dd>
            <p className={styles.metricHint}>{admission.reserved_inbound_headroom} reserved for inbound</p>
          </div>

          <div className={styles.metric}>
            <div className={styles.metricTop}>
              <dt>Pending outcomes</dt>
              <span className={styles.metricIcon} aria-hidden="true"><Clock size={14} /></span>
            </div>
            <dd>{pendingDispositions}</dd>
            <p className={styles.metricHint}>{pendingDispositions > 0 ? "Resolve before next dial" : "Queue clear"}</p>
          </div>

          <div className={styles.metric}>
            <div className={styles.metricTop}>
              <dt>My call endpoint</dt>
              <span className={styles.metricIcon} aria-hidden="true"><Smartphone size={14} /></span>
            </div>
            <dd>{admission.endpoint_configured ? (admission.endpoint_masked ?? "Configured") : "Not set"}</dd>
            <p className={styles.metricHint}>
              {endpointIsCallerId ? "Matches ExoPhone — use your personal mobile" : "Rings first when you place a call"}
            </p>
            <button type="button" className={styles.inlineAction} onClick={() => setEditingEndpoint((open) => !open)}>
              {editingEndpoint ? "Close" : admission.endpoint_configured ? "Change endpoint" : "Set endpoint"}
            </button>
          </div>
        </dl>
      )}

      {showEndpointForm && canCall && (
        <form className={styles.endpointBox} onSubmit={saveEndpoint} aria-label="Configure my calling endpoint">
          <div>
            <h3>Set your personal call endpoint (Your phone)</h3>
            <p>
              {endpointIsCallerId
                ? `Your endpoint currently matches the company ExoPhone (${callerIdDisplay}). Enter YOUR own Exotel-registered mobile number (for example 6383978448) so Exotel rings your phone first and bridges to your friend or customer.`
                : `Enter YOUR own Exotel-registered mobile number (for example 6383978448). When you click Place call, Exotel calls your mobile first using Caller ID ${callerIdDisplay}, then connects you to the recipient. Never put the ExoPhone or your friend's number here.`}
            </p>
          </div>
          <div className={styles.fieldRow}>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Your registered mobile number</span>
              <input
                className={styles.input}
                type="tel"
                value={endpointInput}
                onChange={(event) => setEndpointInput(event.target.value)}
                placeholder="6383978448 or +91 63839 78448"
                maxLength={32}
                required
              />
            </label>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Country</span>
              <input
                className={styles.input}
                type="text"
                value={endpointCountry}
                onChange={(event) => setEndpointCountry(event.target.value.toUpperCase())}
                maxLength={2}
                minLength={2}
                pattern="[A-Za-z]{2}"
                required
              />
            </label>
          </div>
          <div className={styles.rowActions}>
            <button type="submit" className={styles.primaryBtn} disabled={contextPanel.busy || !endpointInput.trim()}>
              {contextPanel.busy ? "Saving…" : "Save endpoint"}
            </button>
            {!endpointMissing && !endpointIsCallerId && (
              <button type="button" className={styles.secondaryBtn} onClick={() => setEditingEndpoint(false)}>
                Cancel
              </button>
            )}
          </div>
        </form>
      )}

      {(showDialerAndMetrics || showLiveMonitor) && <div className={styles.bentoGrid}>
        {showDialerAndMetrics && canCall && (
          <section className={styles.panel} aria-labelledby="start-call-title">
            <div className={styles.panelHeader}>
              <div>
                <h3 id="start-call-title">Start a call</h3>
                <p>Call an assigned lead or follow-up in your scope.</p>
              </div>
              <div className={styles.segmented} role="group" aria-label="Dial target type">
                {session.permissions.includes("telephony.manual_dial") && <button
                  type="button"
                  aria-pressed={dialMode === "number"}
                  onClick={() => setDialMode("number")}
                >
                  Phone number
                </button>}
                <button
                  type="button"
                  aria-pressed={dialMode === "lead"}
                  onClick={() => setDialMode("lead")}
                >
                  Existing lead
                </button>
              </div>
            </div>

            {admission && (
              <div className={styles.bridgePath} aria-label="Call connection path">
                <span className={styles.bridgeStep}>
                  <small>1. Your endpoint:</small>
                  {admission.endpoint_configured ? (admission.endpoint_masked ?? "Configured") : "Not set"}
                </span>
                <span className={styles.bridgeArrow} aria-hidden="true">→</span>
                <span className={styles.bridgeStep}>
                  <small>2. Caller ID:</small>
                  {callerIdDisplay}
                </span>
                <span className={styles.bridgeArrow} aria-hidden="true">→</span>
                <span className={styles.bridgeStep}>
                  <small>3. Recipient:</small>
                  {dialMode === "number" ? (destination.trim() || "Friend / customer") : (leadId.trim() || "Selected lead")}
                </span>
              </div>
            )}

            {(endpointMissing || endpointIsCallerId) && (
              <div className={styles.calloutWarn} role="status">
                <span>
                  {endpointIsCallerId
                    ? `Your endpoint cannot match the ExoPhone (${callerIdDisplay}). Save your own mobile number above before calling.`
                    : "Save your own mobile number in the endpoint setup panel above before placing a call."}
                </span>
              </div>
            )}

            {quotaBlocked && admission && (
              <div className={styles.calloutError} role="status">
                <span>
                  {activeCallId
                    ? "Outbound dialling is locked while your active call is in progress."
                    : pendingDispositions > 0
                      ? `Complete ${pendingDispositions} pending call disposition(s) before placing another call.`
                      : admission.employee_daily_used >= admission.employee_daily_limit
                        ? "Your daily call limit has been reached."
                        : "Account outbound capacity is currently reserved for inbound calls."}
                </span>
                {activeCallId && (
                  <div className={styles.rowActions}>
                    <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={() => abortCallSession(activeCallId)}>
                      <XCircle size={14} aria-hidden="true" />
                      Abort stuck call
                    </button>
                    {activeCall?.id === activeCallId && activeCall.provider_call_id === null && (
                      <button type="button" className={styles.compactBtn} disabled={listPanel.busy} onClick={() => deleteCallSession(activeCallId)}>
                        <Trash2 size={14} aria-hidden="true" />
                        Delete attempt
                      </button>
                    )}
                  </div>
                )}
              </div>
            )}

            <form className={styles.formGrid} onSubmit={startCall} aria-label="Place call">
              {dialMode === "number" ? (
                <>
                  <div className={styles.fieldRow}>
                    <label className={styles.field}>
                        <span className={styles.fieldLabel}>Customer phone number</span>
                      <input
                        className={styles.input}
                        type="tel"
                        value={destination}
                        onChange={(event) => setDestination(event.target.value)}
                        placeholder="Recipient mobile (not ExoPhone)"
                        maxLength={32}
                        required
                        disabled={admission !== null && !admission.manual_dial_allowed}
                      />
                      <span className={styles.fieldHint}>
                        Enter the 10-digit mobile number you want to call (whitelisted in Exotel for trial accounts). Do not enter your own endpoint or {callerIdDisplay}.
                      </span>
                    </label>

                    <label className={styles.field}>
                      <span className={styles.fieldLabel}>Country</span>
                      <input
                        className={styles.input}
                        type="text"
                        value={country}
                        onChange={(event) => setCountry(event.target.value.toUpperCase())}
                        maxLength={2}
                        minLength={2}
                        pattern="[A-Za-z]{2}"
                        title="Two-letter country code, such as IN"
                        required
                        disabled={admission !== null && !admission.manual_dial_allowed}
                      />
                    </label>
                  </div>
                  {admission && !admission.manual_dial_allowed && (
                    <div className={styles.calloutWarn} role="status">
                      <span>Manual dialling is disabled by policy. Switch to Existing lead to call an assigned lead.</span>
                    </div>
                  )}
                </>
              ) : (
                <div className={styles.twoCol}>
                  <label className={styles.field}>
                    <span className={styles.fieldLabel}>Lead ID</span>
                    <input
                      className={styles.input}
                      type="text"
                      value={leadId}
                      onChange={(event) => setLeadId(event.target.value)}
                      placeholder="Paste ULID from Lead profile"
                      maxLength={48}
                      required
                    />
                  </label>
                  <label className={styles.field}>
                    <span className={styles.fieldLabel}>Call purpose</span>
                    <select
                      className={styles.select}
                      value={purpose}
                      onChange={(event) => setPurpose(event.target.value as typeof purpose)}
                    >
                      <option value="lead_follow_up">Lead follow-up</option>
                      <option value="callback">Requested callback</option>
                    </select>
                  </label>
                </div>
              )}

              <button
                type="submit"
                className={styles.primaryBtn}
                disabled={
                  listPanel.busy
                  || dialBlocked
                  || (dialMode === "number" && admission !== null && !admission.manual_dial_allowed)
                  || (dialMode === "lead" ? !leadId.trim() : !destination.trim())
                }
              >
                <PhoneForwarded size={16} aria-hidden="true" />
                {listPanel.busy ? "Placing call…" : "Place call"}
              </button>
            </form>
          </section>
        )}

        {showLiveMonitor && <section className={styles.panel} aria-label="Live call monitor">
          <div className={styles.panelHeader}>
            <div>
              <h3>{activeCall ? `${activeCall.direction === "outbound" ? "Outbound" : "Inbound"} · ${activeCall.destination_masked ?? "Masked"}` : "Live call monitor"}</h3>
              <p>
                {activeCall
                  ? `${activeCall.lead_title ?? activeCall.contact_name ?? "Direct dial"}${activeCall.public_identity ? ` · Caller ID ${activeCall.public_identity}` : ""}`
                  : "Select any call below or place a new call to monitor real-time progression and dispositions."}
              </p>
            </div>
            {activeCall && (
              <div className={styles.rowActions}>
                <span className={`${styles.pill} ${statePillClass[activeCall.state]}`}>
                  {stateLabels[activeCall.state]}
                  {activeCall.terminal_outcome ? ` · ${outcomeLabels[activeCall.terminal_outcome] ?? activeCall.terminal_outcome}` : ""}
                </span>
                {activeCall.state !== "terminal" && activeCall.provider_call_id !== null && (
                  <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={refreshAll}>
                    <RefreshCw size={13} aria-hidden="true" />
                    Sync status
                  </button>
                )}
                {(activeCall.state === "requested" || activeCall.state === "ringing") && (
                  <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={() => abortCallSession(activeCall.id)}>
                    <XCircle size={14} aria-hidden="true" />
                    Abort call
                  </button>
                )}
                {activeCall.provider_call_id === null && (
                  <button type="button" className={styles.compactBtn} disabled={listPanel.busy} onClick={() => deleteCallSession(activeCall.id)}>
                    <Trash2 size={14} aria-hidden="true" />
                    Delete
                  </button>
                )}
              </div>
            )}
          </div>

          {activeCall ? (
            <>
              {activeCall.dispatch_error && (
                <div className={styles.calloutError} role="alert">
                  <span><ShieldAlert size={15} aria-hidden="true" /> Provider notice: {activeCall.dispatch_error}</span>
                </div>
              )}

              {simulationEnabled && (
                <div className={styles.simBar} role="group" aria-label="Provider event simulation">
                  <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={() => simulate("ringing")}>
                    Simulate Ringing
                  </button>
                  <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={() => simulate("answered")}>
                    Simulate Answered
                  </button>
                  <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={() => simulate("terminal", "completed")}>
                    Simulate Completed
                  </button>
                  <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={() => simulate("terminal", "no_answer")}>
                    Simulate No Answer
                  </button>
                </div>
              )}

              <dl className={styles.metaGrid}>
                <div>
                  <dt>Provider Call ID</dt>
                  <dd>{activeCall.provider_call_id ?? "Pending"}</dd>
                </div>
                <div>
                  <dt>Requested</dt>
                  <dd><time dateTime={activeCall.requested_at}>{new Date(activeCall.requested_at).toLocaleTimeString()}</time></dd>
                </div>
                <div>
                  <dt>Connected</dt>
                  <dd>{activeCall.connected_at ? new Date(activeCall.connected_at).toLocaleTimeString() : "—"}</dd>
                </div>
                <div>
                  <dt>Duration</dt>
                  <dd>{activeCall.duration_seconds !== null && activeCall.duration_seconds !== undefined ? `${activeCall.duration_seconds}s` : "—"}</dd>
                </div>
              </dl>

              <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Call legs">
                <table>
                  <thead>
                    <tr>
                      <th scope="col">Order</th>
                      <th scope="col">Role</th>
                      <th scope="col">Participant</th>
                      <th scope="col">Endpoint</th>
                      <th scope="col">State</th>
                      <th scope="col">Outcome</th>
                    </tr>
                  </thead>
                  <tbody>
                    {activeCall.legs.map((leg) => (
                      <tr key={leg.id}>
                        <td>{leg.transfer_order}</td>
                        <td>{leg.role}</td>
                        <td>{leg.employee_name ?? "Customer"}</td>
                        <td>{leg.endpoint_masked ?? "—"}</td>
                        <td><span className={`${styles.pill} ${statePillClass[leg.state]}`}>{leg.state}</span></td>
                        <td>{leg.terminal_outcome ? (outcomeLabels[leg.terminal_outcome] ?? leg.terminal_outcome) : "—"}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              {activeCall.state === "terminal" && activeCall.disposition?.status === "pending" && (
                <div className={styles.dispositionCard}>
                  <h4>Required call disposition</h4>
                  {oneTapOutcomes.has(activeCall.disposition.technical_outcome) && (
                    <div className={styles.oneTapRow} role="group" aria-label="One-tap technical outcomes">
                      <button type="button" className={styles.secondaryBtn} disabled={detailPanel.busy} onClick={() => confirmOneTap(false)}>
                        <CheckCircle2 size={15} aria-hidden="true" />
                        Confirm {outcomeLabels[activeCall.disposition.technical_outcome] ?? activeCall.disposition.technical_outcome}
                      </button>
                      <button type="button" className={styles.secondaryBtn} disabled={detailPanel.busy} onClick={() => confirmOneTap(true)}>
                        Confirm &amp; schedule retry
                      </button>
                    </div>
                  )}

                  <form className={styles.formGrid} onSubmit={saveDisposition} aria-label="Save required disposition">
                    <div className={styles.twoCol}>
                      {dispositionCatalogItems.length > 0 ? (
                        <label className={styles.field}>
                          <span className={styles.fieldLabel}>Catalog outcome</span>
                          <select className={styles.select} value={catalogItemId} onChange={(event) => setCatalogItemId(event.target.value)}>
                            <option value="">Custom / manual outcome</option>
                            {dispositionCatalogItems.map((item) => (
                              <option key={item.id} value={item.id}>{item.label}</option>
                            ))}
                          </select>
                        </label>
                      ) : null}

                      {!catalogItemId && (
                        <label className={styles.field}>
                          <span className={styles.fieldLabel}>Disposition outcome</span>
                          <input
                            className={styles.input}
                            type="text"
                            value={outcomeLabel}
                            onChange={(event) => setOutcomeLabel(event.target.value)}
                            maxLength={120}
                            required
                          />
                        </label>
                      )}

                      {activeCall.lead_id && stageCatalogItems.length > 0 && (
                        <label className={styles.field}>
                          <span className={styles.fieldLabel}>Update lead stage</span>
                          <select className={styles.select} value={stageId} onChange={(event) => setStageId(event.target.value)}>
                            <option value="">Keep current stage</option>
                            {stageCatalogItems.map((stage) => (
                              <option key={stage.id} value={stage.id}>{stage.label}</option>
                            ))}
                          </select>
                        </label>
                      )}

                      <label className={styles.field}>
                        <span className={styles.fieldLabel}>Follow-up callback (optional)</span>
                        <input
                          className={styles.input}
                          type="datetime-local"
                          value={followUpAt}
                          onChange={(event) => setFollowUpAt(event.target.value)}
                        />
                      </label>
                    </div>

                    <label className={styles.field}>
                      <span className={styles.fieldLabel}>Call notes</span>
                      <textarea
                        className={styles.textarea}
                        value={dispositionNotes}
                        onChange={(event) => setDispositionNotes(event.target.value)}
                        placeholder="Summarize the conversation and any next steps…"
                        maxLength={2000}
                      />
                    </label>

                    <button type="submit" className={styles.primaryBtn} disabled={detailPanel.busy}>
                      {detailPanel.busy ? "Saving…" : "Save disposition"}
                    </button>
                  </form>
                </div>
              )}
            </>
          ) : (
            <div className={styles.emptyState}>
              <PhoneCall size={26} aria-hidden="true" />
              <strong>No active call selected</strong>
              <p>Start a call on the left or pick a recent call below to inspect legs, durations, and required dispositions.</p>
            </div>
          )}
        </section>}
      </div>}

      {showCalls && <section className={styles.panel} aria-labelledby="dispositions-queue-title">
        <div className={styles.panelHeader}>
          <div>
            <h3 id="dispositions-queue-title">Pending &amp; supervisor dispositions</h3>
            <p>Unresolved outcomes block subsequent outbound calls until completed or resolved by a supervisor.</p>
          </div>
          <label className={styles.checkboxLabel}>
            <input
              type="checkbox"
              checked={includeCompletedDispositions}
              onChange={(event) => setIncludeCompletedDispositions(event.target.checked)}
            />
            Show completed (for corrections)
          </label>
        </div>

        <Feedback error={dispositionsPanel.error} notice={dispositionsPanel.notice} />

        {resolvingItem && canResolveOthers && (
          <form className={styles.endpointBox} onSubmit={submitSupervisorAction} aria-label="Supervisor disposition action">
            <div className={styles.twoCol}>
              <label className={styles.field}>
                <span className={styles.fieldLabel}>{resolvingItem.status === "completed" ? "Corrected outcome" : "Supervisor outcome"}</span>
                <input
                  className={styles.input}
                  type="text"
                  value={supervisorOutcome}
                  onChange={(event) => setSupervisorOutcome(event.target.value)}
                  maxLength={120}
                  required
                />
              </label>
              <label className={styles.field}>
                <span className={styles.fieldLabel}>Audit reason</span>
                <input
                  className={styles.input}
                  type="text"
                  value={supervisorReason}
                  onChange={(event) => setSupervisorReason(event.target.value)}
                  minLength={3}
                  maxLength={500}
                  required
                />
              </label>
            </div>
            <label className={styles.field}>
              <span className={styles.fieldLabel}>Notes</span>
              <textarea
                className={styles.textarea}
                value={supervisorNotes}
                onChange={(event) => setSupervisorNotes(event.target.value)}
                maxLength={2000}
              />
            </label>
            <div className={styles.rowActions}>
              <button type="submit" className={styles.primaryBtn} disabled={dispositionsPanel.busy}>
                {resolvingItem.status === "completed" ? "Append correction" : "Resolve disposition"}
              </button>
              <button type="button" className={styles.secondaryBtn} onClick={() => setResolvingItem(null)}>Cancel</button>
            </div>
          </form>
        )}

        <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Dispositions queue">
          <table>
            <thead>
              <tr>
                <th scope="col">Call</th>
                <th scope="col">Accountable employee</th>
                <th scope="col">Technical</th>
                <th scope="col">Status</th>
                <th scope="col">Outcome</th>
                <th scope="col">Actions</th>
              </tr>
            </thead>
            <tbody>
              {dispositionsPanel.data?.data.length ? (
                dispositionsPanel.data.data.map((item) => (
                  <tr key={item.id}>
                    <td>
                      <button type="button" className={styles.linkBtn} onClick={() => setSelectedId(item.call_session_id)}>
                        {item.destination_masked ?? item.call_session_id}
                      </button>
                    </td>
                    <td>{item.accountable_employee_name ?? "Unassigned"}</td>
                    <td>{outcomeLabels[item.technical_outcome] ?? item.technical_outcome}</td>
                    <td>
                      <span className={`${styles.pill} ${item.status === "supervisor_queue" ? styles.pillDanger : item.status === "pending" ? styles.pillRinging : styles.pillConnected}`}>
                        {item.status.replace("_", " ")}
                      </span>
                    </td>
                    <td>{item.outcome_label ?? "—"}</td>
                    <td>
                      {canResolveOthers && (
                        <button
                          type="button"
                          className={styles.compactBtn}
                          onClick={() => {
                            setResolvingItem(item);
                            setSupervisorOutcome(item.outcome_label ?? outcomeLabels[item.technical_outcome] ?? "Resolved");
                            setSupervisorNotes(item.notes ?? "");
                          }}
                        >
                          {item.status === "completed" ? "Correct" : "Supervisor resolve"}
                        </button>
                      )}
                    </td>
                  </tr>
                ))
              ) : (
                <tr><td colSpan={6}>{session.role === "employee" ? "No calls awaiting an outcome." : "No dispositions in this queue."}</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </section>}

      {showCallbacks && <section className={styles.panel} aria-labelledby="tasks-queue-title">
        <div className={styles.panelHeader}>
          <div>
            <h3 id="tasks-queue-title">Callback &amp; follow-up tasks</h3>
            <p>Scheduled retries and missed-call callbacks in your scope.</p>
          </div>
          <label className={styles.field}>
            <select className={styles.select} aria-label="Filter tasks by status" value={taskStatusFilter} onChange={(event) => setTaskStatusFilter(event.target.value)}>
              <option value="">All statuses</option>
              <option value="open">Open</option>
              <option value="escalated">Escalated</option>
              <option value="completed">Completed</option>
            </select>
          </label>
        </div>

        <Feedback error={tasksPanel.error} notice={tasksPanel.notice} />
        <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Callback tasks">
          <table>
            <thead>
              <tr>
                <th scope="col">Task</th>
                <th scope="col">Kind</th>
                <th scope="col">Assignee</th>
                <th scope="col">Due</th>
                <th scope="col">Status</th>
                <th scope="col">Attempts</th>
                <th scope="col">Actions</th>
              </tr>
            </thead>
            <tbody>
              {tasksPanel.data?.data.length ? (
                tasksPanel.data.data.map((task) => (
                  <tr key={task.id} id={`callback-${task.id}`}>
                    <td>{task.title}{task.lead_title ? ` (${task.lead_title})` : ""}</td>
                    <td>{task.kind === "missed_call_callback" ? "Missed callback" : "Follow-up"}</td>
                    <td>{task.assigned_employee_name ?? "Team queue"}</td>
                    <td>
                      <time dateTime={task.due_at}>{new Date(task.due_at).toLocaleString()}</time>
                      {task.is_overdue && <span className={`${styles.pill} ${styles.pillDanger}`}>Overdue</span>}
                    </td>
                    <td><span className={styles.pill}>{task.status}</span></td>
                    <td>{task.attempts}</td>
                    <td>
                      <div className={styles.rowActions}>
                        {canCall && (task.status === "open" || task.status === "escalated") && (
                          <button type="button" className={styles.compactBtn} disabled={dialBlocked || tasksPanel.busy} onClick={() => callbackFromTask(task.id)}>
                            Place callback
                          </button>
                        )}
                        {task.status !== "completed" && (
                          <>
                            <button type="button" className={styles.compactBtn} disabled={tasksPanel.busy} onClick={() => updateTaskStatus(task.id, "completed")}>
                              Complete
                            </button>
                            <a className={styles.compactBtn} href="#communications/work">Manage deadline</a>
                            {canManageTasks && task.status !== "escalated" && (
                              <button type="button" className={styles.compactBtn} disabled={tasksPanel.busy} onClick={() => updateTaskStatus(task.id, "escalated")}>
                                Escalate
                              </button>
                            )}
                          </>
                        )}
                      </div>
                    </td>
                  </tr>
                ))
              ) : (
                <tr><td colSpan={7}>{session.role === "employee" ? "No callbacks assigned to you yet. When a follow-up or missed call is routed to you, it will appear here." : "No callback or follow-up tasks in your scope."}</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </section>}

      {showCalls && <section className={styles.panel} aria-labelledby="recent-calls-title">
        <div className={styles.panelHeader}>
          <div>
            <h3 id="recent-calls-title">Recent calls</h3>
            <p>Click any destination to load its full timeline and legs into the Live call monitor.</p>
          </div>
          <label className={styles.field}>
            <select
              className={styles.select}
              aria-label="Filter recent calls by state"
              value={stateFilter}
              onChange={(event) => { setPage(1); setStateFilter(event.target.value); }}
            >
              <option value="">All states</option>
              <option value="requested">Requested</option>
              <option value="ringing">Ringing</option>
              <option value="connected">Connected</option>
              <option value="terminal">Ended</option>
            </select>
          </label>
        </div>

        <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Call sessions">
          <table>
            <thead>
              <tr>
                <th scope="col">Direction</th>
                <th scope="col">Destination</th>
                <th scope="col">Lead / Employee</th>
                <th scope="col">State</th>
                <th scope="col">Outcome</th>
                <th scope="col">Disposition</th>
                <th scope="col">Started</th>
                <th scope="col">Actions</th>
              </tr>
            </thead>
            <tbody>
              {listPanel.data?.data.length ? (
                listPanel.data.data.map((row) => (
                  <tr key={row.id}>
                    <td>{row.direction}</td>
                    <td>
                      <button type="button" className={styles.linkBtn} onClick={() => setSelectedId(row.id)}>
                        {row.destination_masked ?? row.id}
                      </button>
                    </td>
                    <td>{row.lead_title ?? row.employee_name ?? "Manual"}</td>
                    <td><span className={`${styles.pill} ${statePillClass[row.state]}`}>{stateLabels[row.state]}</span></td>
                    <td>{row.terminal_outcome ? (outcomeLabels[row.terminal_outcome] ?? row.terminal_outcome) : "—"}</td>
                    <td>{row.disposition ? `${row.disposition.status} (${outcomeLabels[row.disposition.technical_outcome] ?? row.disposition.technical_outcome})` : "—"}</td>
                    <td><time dateTime={row.requested_at}>{new Date(row.requested_at).toLocaleString()}</time></td>
                    <td>
                      <div className={styles.rowActions}>
                        <button type="button" className={styles.compactBtn} onClick={() => setSelectedId(row.id)}>
                          View
                        </button>
                        {(row.state === "requested" || row.state === "ringing") && (
                          <button type="button" className={styles.compactBtn} disabled={detailPanel.busy} onClick={() => abortCallSession(row.id)}>
                            Abort
                          </button>
                        )}
                        {row.provider_call_id === null && (
                          <button type="button" className={styles.compactBtn} disabled={listPanel.busy} onClick={() => deleteCallSession(row.id)}>
                            Delete
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ))
              ) : (
                <tr><td colSpan={8}>{session.role === "employee" ? "No call sessions recorded for your account yet." : "No call sessions recorded in your scope yet."}</td></tr>
              )}
            </tbody>
          </table>
        </div>
        {listPanel.data && <PageControls meta={listPanel.data.meta} change={setPage} label="Call pages" />}
      </section>}

      {focus === "full" && isAdmin && (
        <CentralTelephonySettingsPanel
          onSessionExpired={onSessionExpired}
          onSaved={refreshAll}
        />
      )}

      {focus === "full" && <TelephonyTrafficAndRoster
        overview={availabilityPanel.data}
        busy={availabilityPanel.busy}
        error={availabilityPanel.error}
        notice={availabilityPanel.notice}
        isSupervisor={isSupervisor}
        branchFilter={rosterBranchFilter}
        statusFilter={rosterStatusFilter}
        onBranchFilterChange={setRosterBranchFilter}
        onStatusFilterChange={setRosterStatusFilter}
        onStatusChange={changeMyStatus}
        onRefresh={() => availabilityPanel.refresh()}
      />}

      {focus === "full" && isAdmin && (
        <section className={styles.panel} aria-labelledby="inbox-title">
          <div className={styles.panelHeader}>
            <div>
              <h3 id="inbox-title">Provider event inbox &amp; reconciliation</h3>
              <p>Webhook deliveries and stale-session recovery status.</p>
            </div>
            <button type="button" className={styles.secondaryBtn} disabled={inboxPanel.busy} onClick={runReconcile}>
              {inboxPanel.busy ? "Reconciling…" : "Reconcile stale calls"}
            </button>
          </div>
          <Feedback error={inboxPanel.error} notice={inboxPanel.notice} />
          <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Provider event inbox">
            <table>
              <thead>
                <tr>
                  <th scope="col">Provider</th>
                  <th scope="col">Event</th>
                  <th scope="col">Call ID</th>
                  <th scope="col">Status</th>
                  <th scope="col">Attempts</th>
                  <th scope="col">Received</th>
                </tr>
              </thead>
              <tbody>
                {inboxPanel.data?.data.length ? (
                  inboxPanel.data.data.map((item) => (
                    <tr key={item.id}>
                      <td>{item.provider}</td>
                      <td>{item.event_type}</td>
                      <td>{item.provider_call_id ?? "—"}</td>
                      <td><span className={styles.pill}>{item.processing_status}</span></td>
                      <td>{item.attempts}</td>
                      <td><time dateTime={item.received_at}>{new Date(item.received_at).toLocaleString()}</time></td>
                    </tr>
                  ))
                ) : (
                  <tr><td colSpan={6}>No provider events received yet.</td></tr>
                )}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </section>
  );
}
