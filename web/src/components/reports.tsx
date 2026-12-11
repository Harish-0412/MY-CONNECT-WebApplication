"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { BarChart3, Download, RefreshCw, RotateCcw } from "lucide-react";
import {
  api,
  ApiError,
  type BillingReconciliationItem,
  type EmployeeSession,
  type ProviderRateCard,
  type ReportDashboardResponse,
  type ReportDashboardType,
  type ReportExportItem,
  type ReportFilterOptions,
  type ReportRollupRun,
  type ReportSnapshot,
  type UsageReconciliationItem,
} from "../lib/api";
import { message } from "./identity-forms";
import { PageControls } from "./management-panel";
import styles from "./reports.module.css";

type ActiveTab = ReportDashboardType | "reconciliation" | "exports";

const ALL_DASHBOARDS: { id: ReportDashboardType; label: string; requireStructure?: boolean }[] = [
  { id: "branch", label: "Branch", requireStructure: true },
  { id: "team", label: "Team", requireStructure: true },
  { id: "employee", label: "Employee" },
  { id: "campaign", label: "Campaign" },
  { id: "source", label: "Lead Source" },
];

type FilterState = {
  from: string;
  to: string;
  granularity: "daily" | "hourly";
  branch_id: string;
  department_id: string;
  team_id: string;
  employee_id: string;
  campaign_id: string;
  source_id: string;
  direction: string;
  call_status: string;
  stage_id: string;
  disposition_id: string;
  page: number;
};

const emptyFilters = (from = "", to = ""): FilterState => ({
  from,
  to,
  granularity: "daily",
  branch_id: "",
  department_id: "",
  team_id: "",
  employee_id: "",
  campaign_id: "",
  source_id: "",
  direction: "",
  call_status: "",
  stage_id: "",
  disposition_id: "",
  page: 1,
});

export default function ReportsWorkspace({
  session,
  onSessionExpired,
}: {
  session: EmployeeSession;
  onSessionExpired: () => void;
}) {
  const canStructure = session.permissions.includes("structure.read");
  const canGovernance = session.permissions.includes("governance.manage");

  const permittedDashboards = useMemo(
    () => ALL_DASHBOARDS.filter((d) => !d.requireStructure || canStructure),
    [canStructure],
  );

  const [tab, setTab] = useState<ActiveTab>(() => permittedDashboards[0]?.id ?? "employee");
  const [options, setOptions] = useState<ReportFilterOptions | null>(null);
  const [filters, setFilters] = useState<FilterState>(() => emptyFilters());
  const [dashboard, setDashboard] = useState<ReportDashboardResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  // Drill-down state
  const [drillEntity, setDrillEntity] = useState<"calls" | "leads" | "tasks" | "dispositions" | null>(null);
  const [drillPage, setDrillPage] = useState(1);
  const [drillRows, setDrillRows] = useState<Record<string, unknown>[]>([]);
  const [drillMeta, setDrillMeta] = useState({ page: 1, per_page: 25, total: 0 });
  const [drillLoading, setDrillLoading] = useState(false);

  // Exports & reconciliation state
  const [exportsList, setExportsList] = useState<ReportExportItem[]>([]);
  const [usageRows, setUsageRows] = useState<UsageReconciliationItem[]>([]);
  const [billingData, setBillingData] = useState<{ rate_cards: ProviderRateCard[]; reconciliations: BillingReconciliationItem[] } | null>(null);
  const [snapshotData, setSnapshotData] = useState<{ snapshots: ReportSnapshot[]; runs: ReportRollupRun[] } | null>(null);

  const [rateProvider, setRateProvider] = useState("exotel");
  const [rateAccountKey, setRateAccountKey] = useState("default");
  const [rateCategory, setRateCategory] = useState<"outbound_voice" | "inbound_voice" | "connected_minute">("outbound_voice");
  const [ratePerMin, setRatePerMin] = useState("0.60");
  const [reportedAmount, setReportedAmount] = useState("");

  const handleError = useCallback(
    (cause: unknown) => {
      if (cause instanceof ApiError && cause.status === 401) {
        onSessionExpired();
      } else {
        setError(message(cause));
      }
    },
    [onSessionExpired],
  );

  useEffect(() => {
    let active = true;
    void api
      .reportOptions()
      .then((opts) => {
        if (active) setOptions(opts);
      })
      .catch(handleError);
    return () => {
      active = false;
    };
  }, [handleError]);

  const loadTab = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      if (tab === "exports") {
        setExportsList(await api.listReportExports());
      } else if (tab === "reconciliation") {
        const [usage, billing, snaps] = await Promise.all([
          api.usageReconciliations(),
          api.billingReconciliations(),
          api.reportSnapshots(),
        ]);
        setUsageRows(usage.data);
        setBillingData(billing);
        setSnapshotData(snaps);
      } else {
        const res = await api.reportDashboard(tab, filters);
        setDashboard(res);
      }
    } catch (cause) {
      handleError(cause);
    } finally {
      setLoading(false);
    }
  }, [tab, filters, handleError]);

  useEffect(() => {
    let active = true;
    void Promise.resolve().then(async () => {
      if (active) await loadTab();
    });
    return () => {
      active = false;
    };
  }, [loadTab]);

  useEffect(() => {
    if (!drillEntity || tab === "exports" || tab === "reconciliation") return;
    let active = true;
    void Promise.resolve().then(async () => {
      if (!active) return;
      setDrillLoading(true);
      try {
        const res = await api.reportDrillDown(drillEntity, { ...filters, page: drillPage });
        if (!active) return;
        setDrillRows(res.data);
        setDrillMeta(res.meta);
      } catch (cause) {
        if (active) handleError(cause);
      } finally {
        if (active) setDrillLoading(false);
      }
    });
    return () => {
      active = false;
    };
  }, [drillEntity, drillPage, filters, tab, handleError]);

  async function submitExport(format: "csv" | "xlsx") {
    if (tab === "exports" || tab === "reconciliation") return;
    setError("");
    setNotice("");
    try {
      const created = await api.requestReportExport({
        ...filters,
        dashboard_type: tab,
        format,
      });
      setNotice(`Export queued (${created.format.toUpperCase()}, ID ${created.id}). Open Exports tab to download.`);
    } catch (cause) {
      handleError(cause);
    }
  }

  async function triggerRollupRebuild() {
    setError("");
    setNotice("");
    try {
      const from = filters.from || dashboard?.filters.from || new Date().toISOString().slice(0, 10);
      const to = filters.to || dashboard?.filters.to || new Date().toISOString().slice(0, 10);
      const res = await api.rebuildReportRollups({
        from,
        to,
        granularity: "both",
        reason: "Manual reporting workspace rollup rebuild",
      });
      setNotice(`Rollup rebuild ${res.status}: ${res.rows_written} bucket rows written.`);
      void loadTab();
    } catch (cause) {
      handleError(cause);
    }
  }

  async function triggerSnapshot() {
    setError("");
    setNotice("");
    try {
      const from = filters.from || dashboard?.filters.from || new Date().toISOString().slice(0, 10);
      const to = filters.to || dashboard?.filters.to || new Date().toISOString().slice(0, 10);
      const snap = await api.createReportSnapshot({
        snapshot_type: "manual",
        from,
        to,
        reason: "Snapshot captured from reporting workspace",
      });
      setNotice(`Immutable snapshot rev ${snap.revision} created (${snap.immutable_hash.slice(0, 12)}…).`);
      void loadTab();
    } catch (cause) {
      handleError(cause);
    }
  }

  async function triggerUsageRecon() {
    setError("");
    setNotice("");
    try {
      const from = filters.from || dashboard?.filters.from || new Date().toISOString().slice(0, 10);
      const to = filters.to || dashboard?.filters.to || new Date().toISOString().slice(0, 10);
      const res = await api.runUsageReconciliation({ from, to });
      setNotice(`Usage reconciliation completed: ${res.total_entries} records compared.`);
      void loadTab();
    } catch (cause) {
      handleError(cause);
    }
  }

  async function saveRateAndReconcileBilling() {
    setError("");
    setNotice("");
    try {
      const from = filters.from || dashboard?.filters.from || new Date().toISOString().slice(0, 10);
      const to = filters.to || dashboard?.filters.to || new Date().toISOString().slice(0, 10);
      await api.saveRateCard({
        provider: rateProvider,
        provider_account_key: rateAccountKey,
        usage_category: rateCategory,
        rate_per_minute: Number(ratePerMin || "0"),
        effective_from: from,
      });
      await api.runBillingReconciliation({
        billing_period_start: from,
        billing_period_end: to,
        provider: rateProvider,
        provider_account_key: rateAccountKey,
        usage_category: rateCategory,
        provider_reported_amount: reportedAmount !== "" ? Number(reportedAmount) : null,
      });
      setNotice("Rate card saved and billing reconciliation computed.");
      void loadTab();
    } catch (cause) {
      handleError(cause);
    }
  }

  const maxSeriesCalls = useMemo(
    () => Math.max(1, ...(dashboard?.series.map((s) => s.call_count) ?? [1])),
    [dashboard],
  );

  const isDashboard = tab !== "reconciliation" && tab !== "exports";

  return (
    <div className={styles.reports}>
      <div className={styles.tabs} role="tablist" aria-label="Reporting views">
        {permittedDashboards.map((d) => (
          <button
            key={d.id}
            type="button"
            role="tab"
            className={styles.tab}
            aria-selected={tab === d.id}
            onClick={() => {
              setTab(d.id);
              setDrillEntity(null);
            }}
          >
            {d.label}
          </button>
        ))}
        {canGovernance && (
          <button
            type="button"
            role="tab"
            className={styles.tab}
            aria-selected={tab === "reconciliation"}
            onClick={() => {
              setTab("reconciliation");
              setDrillEntity(null);
            }}
          >
            Usage & Billing Reconciliation
          </button>
        )}
        <button
          type="button"
          role="tab"
          className={styles.tab}
          aria-selected={tab === "exports"}
          onClick={() => {
            setTab("exports");
            setDrillEntity(null);
          }}
        >
          Exports
        </button>
      </div>

      {error && (
        <p className={styles.error} role="alert">
          {error}
        </p>
      )}
      {notice && (
        <p className={styles.notice} role="status">
          {notice}
        </p>
      )}

      {isDashboard && (
        <>
          <section className={styles.panel} aria-label="Report filters">
            <div className={styles.panelHead}>
              <h2>
                <BarChart3 size={16} aria-hidden="true" /> Filters ({options?.timezone ?? "UTC"})
              </h2>
              <div className={styles.actions}>
                <button
                  type="button"
                  className={styles.secondaryBtn}
                  onClick={() => {
                    setFilters(emptyFilters());
                    setDrillEntity(null);
                  }}
                >
                  <RotateCcw size={14} aria-hidden="true" /> Reset filters
                </button>
                <button type="button" className={styles.secondaryBtn} onClick={() => void submitExport("csv")}>
                  <Download size={14} aria-hidden="true" /> Export CSV
                </button>
                <button type="button" className={styles.primaryBtn} onClick={() => void submitExport("xlsx")}>
                  <Download size={14} aria-hidden="true" /> Export XLSX
                </button>
              </div>
            </div>

            <div className={styles.filters}>
              <label className={styles.field}>
                From
                <input
                  type="date"
                  value={filters.from || dashboard?.filters.from || ""}
                  onChange={(e) => setFilters((f) => ({ ...f, from: e.target.value, page: 1 }))}
                />
              </label>
              <label className={styles.field}>
                To
                <input
                  type="date"
                  value={filters.to || dashboard?.filters.to || ""}
                  onChange={(e) => setFilters((f) => ({ ...f, to: e.target.value, page: 1 }))}
                />
              </label>
              <label className={styles.field}>
                Granularity
                <select
                  value={filters.granularity}
                  onChange={(e) => setFilters((f) => ({ ...f, granularity: e.target.value === "hourly" ? "hourly" : "daily" }))}
                >
                  <option value="daily">Daily</option>
                  <option value="hourly">Hourly</option>
                </select>
              </label>

              {session.role === "super_admin" && (
                <label className={styles.field}>
                  Branch
                  <select
                    value={filters.branch_id}
                    onChange={(e) => setFilters((f) => ({ ...f, branch_id: e.target.value, team_id: "", employee_id: "", page: 1 }))}
                  >
                    <option value="">All branches</option>
                    {options?.branches.map((b) => (
                      <option key={b.id} value={b.id}>
                        {b.name}
                      </option>
                    ))}
                  </select>
                </label>
              )}

              {(session.role === "super_admin" || session.role === "branch_admin") && (
                <>
                  <label className={styles.field}>
                    Department
                    <select
                      value={filters.department_id}
                      onChange={(e) => setFilters((f) => ({ ...f, department_id: e.target.value, page: 1 }))}
                    >
                      <option value="">All departments</option>
                      {options?.departments.map((d) => (
                        <option key={d.id} value={d.id}>
                          {d.name}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label className={styles.field}>
                    Team
                    <select
                      value={filters.team_id}
                      onChange={(e) => setFilters((f) => ({ ...f, team_id: e.target.value, employee_id: "", page: 1 }))}
                    >
                      <option value="">All teams</option>
                      {options?.teams.map((t) => (
                        <option key={t.id} value={t.id}>
                          {t.name}
                        </option>
                      ))}
                    </select>
                  </label>
                </>
              )}

              {session.role !== "employee" && (
                <label className={styles.field}>
                  Employee
                  <select
                    value={filters.employee_id}
                    onChange={(e) => setFilters((f) => ({ ...f, employee_id: e.target.value, page: 1 }))}
                  >
                    <option value="">All employees</option>
                    {options?.employees.map((emp) => (
                      <option key={emp.id} value={emp.id}>
                        {emp.name}
                      </option>
                    ))}
                  </select>
                </label>
              )}

              <label className={styles.field}>
                Campaign
                <select
                  value={filters.campaign_id}
                  onChange={(e) => setFilters((f) => ({ ...f, campaign_id: e.target.value, page: 1 }))}
                >
                  <option value="">All campaigns</option>
                  {options?.campaigns.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.label}
                    </option>
                  ))}
                </select>
              </label>

              <label className={styles.field}>
                Lead source
                <select
                  value={filters.source_id}
                  onChange={(e) => setFilters((f) => ({ ...f, source_id: e.target.value, page: 1 }))}
                >
                  <option value="">All sources</option>
                  {options?.sources.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.label}
                    </option>
                  ))}
                </select>
              </label>

              <label className={styles.field}>
                Direction
                <select
                  value={filters.direction}
                  onChange={(e) => setFilters((f) => ({ ...f, direction: e.target.value, page: 1 }))}
                >
                  <option value="">All directions</option>
                  <option value="outbound">Outbound</option>
                  <option value="inbound">Inbound</option>
                </select>
              </label>

              <label className={styles.field}>
                Call status
                <select
                  value={filters.call_status}
                  onChange={(e) => setFilters((f) => ({ ...f, call_status: e.target.value, page: 1 }))}
                >
                  <option value="">All statuses</option>
                  <option value="completed">Completed</option>
                  <option value="missed">Missed</option>
                  <option value="no_answer">No answer</option>
                  <option value="busy">Busy</option>
                  <option value="failed">Failed</option>
                  <option value="cancelled">Cancelled</option>
                </select>
              </label>

              <label className={styles.field}>
                Lead stage
                <select
                  value={filters.stage_id}
                  onChange={(e) => setFilters((f) => ({ ...f, stage_id: e.target.value, page: 1 }))}
                >
                  <option value="">All stages</option>
                  {options?.stages.map((st) => (
                    <option key={st.id} value={st.id}>
                      {st.label}
                    </option>
                  ))}
                </select>
              </label>

              <label className={styles.field}>
                Disposition
                <select
                  value={filters.disposition_id}
                  onChange={(e) => setFilters((f) => ({ ...f, disposition_id: e.target.value, page: 1 }))}
                >
                  <option value="">All dispositions</option>
                  {options?.dispositions.map((d) => (
                    <option key={d.id} value={d.id}>
                      {d.label}
                    </option>
                  ))}
                </select>
              </label>
            </div>
          </section>

          {loading && <p className={styles.notice} role="status">Loading report data…</p>}

          {!loading && dashboard && (
            <>
              <section className={styles.kpis} aria-label="Key metrics">
                <button type="button" className={`${styles.kpi} ${styles.kpiBtn}`} onClick={() => { setDrillEntity("calls"); setDrillPage(1); }}>
                  <span className={styles.kpiLabel}>Call count</span>
                  <strong className={styles.kpiValue}>{dashboard.summary.call_count}</strong>
                  <span className={styles.kpiSub}>Answer rate {dashboard.summary.answer_rate}% · Drill down</span>
                </button>
                <div className={styles.kpi}>
                  <span className={styles.kpiLabel}>Missed-call rate</span>
                  <strong className={styles.kpiValue}>{dashboard.summary.missed_call_rate}%</strong>
                  <span className={styles.kpiSub}>{dashboard.summary.missed_calls} missed/no-answer</span>
                </div>
                <div className={styles.kpi}>
                  <span className={styles.kpiLabel}>Avg talk time</span>
                  <strong className={styles.kpiValue}>{dashboard.summary.average_talk_time_seconds}s</strong>
                  <span className={styles.kpiSub}>Total {dashboard.summary.total_talk_seconds}s</span>
                </div>
                <button type="button" className={`${styles.kpi} ${styles.kpiBtn}`} onClick={() => { setDrillEntity("leads"); setDrillPage(1); }}>
                  <span className={styles.kpiLabel}>Lead conversions</span>
                  <strong className={styles.kpiValue}>{dashboard.summary.lead_conversions}</strong>
                  <span className={styles.kpiSub}>Conv. rate {dashboard.summary.conversion_rate}% ({dashboard.summary.leads_created} new) · Drill down</span>
                </button>
                <button type="button" className={`${styles.kpi} ${styles.kpiBtn}`} onClick={() => { setDrillEntity("tasks"); setDrillPage(1); }}>
                  <span className={styles.kpiLabel}>Follow-up completion</span>
                  <strong className={styles.kpiValue}>{dashboard.summary.follow_up_completion_rate}%</strong>
                  <span className={styles.kpiSub}>{dashboard.summary.tasks_completed} / {dashboard.summary.tasks_total} tasks · Drill down</span>
                </button>
                <button type="button" className={`${styles.kpi} ${styles.kpiBtn}`} onClick={() => { setDrillEntity("dispositions"); setDrillPage(1); }}>
                  <span className={styles.kpiLabel}>Disposition completion</span>
                  <strong className={styles.kpiValue}>{dashboard.summary.disposition_completion_rate}%</strong>
                  <span className={styles.kpiSub}>{dashboard.summary.dispositions_completed} / {dashboard.summary.dispositions_total} · Drill down</span>
                </button>
                <div className={styles.kpi}>
                  <span className={styles.kpiLabel}>First response time</span>
                  <strong className={styles.kpiValue}>
                    {dashboard.summary.first_response_time_seconds !== null ? `${dashboard.summary.first_response_time_seconds}s` : "—"}
                  </strong>
                  <span className={styles.kpiSub}>Avg lead-to-first-call</span>
                </div>
                <div className={styles.kpi}>
                  <span className={styles.kpiLabel}>Productivity & Ageing</span>
                  <strong className={styles.kpiValue}>{dashboard.summary.productivity.actions_completed} actions</strong>
                  <span className={styles.kpiSub}>Open lead avg age {dashboard.summary.lead_ageing.average_age_hours}h</span>
                </div>
              </section>

              <section className={styles.panel} aria-label="Time series">
                <div className={styles.panelHead}>
                  <h3>Activity Trend ({dashboard.filters.granularity})</h3>
                </div>
                <div className={styles.chartBars}>
                  {dashboard.series.slice(-14).map((point) => (
                    <div key={point.bucket} className={styles.barCol} title={`${point.bucket}: ${point.call_count} calls, ${point.lead_conversions} conversions`}>
                      <div className={styles.barTrack}>
                        <div
                          className={styles.barFill}
                          style={{ height: `${Math.round((point.call_count / maxSeriesCalls) * 100)}%` }}
                        />
                      </div>
                      <span>{point.bucket.slice(5)}</span>
                    </div>
                  ))}
                </div>
              </section>

              <section className={styles.panel} aria-label="Breakdown table">
                <div className={styles.panelHead}>
                  <h3>{tab.toUpperCase()} Breakdown</h3>
                </div>
                {dashboard.rows.length === 0 ? (
                  <p className={styles.notice}>No records matched the selected filters.</p>
                ) : (
                  <div className={styles.tableWrap}>
                    <table>
                      <thead>
                        <tr>
                          <th>Dimension</th>
                          <th>Calls</th>
                          <th>Answer %</th>
                          <th>Missed %</th>
                          <th>Avg Talk (s)</th>
                          <th>Leads</th>
                          <th>Converted</th>
                          <th>Conv %</th>
                          <th>Follow-ups %</th>
                          <th>Dispositions %</th>
                          <th>Productivity</th>
                        </tr>
                      </thead>
                      <tbody>
                        {dashboard.rows.map((row) => (
                          <tr key={row.dimension_id}>
                            <td>{row.dimension_label}</td>
                            <td>{row.call_count}</td>
                            <td>{row.answer_rate}%</td>
                            <td>{row.missed_call_rate}%</td>
                            <td>{row.average_talk_time_seconds}</td>
                            <td>{row.leads_created}</td>
                            <td>{row.lead_conversions}</td>
                            <td>{row.conversion_rate}%</td>
                            <td>{row.follow_up_completion_rate}%</td>
                            <td>{row.disposition_completion_rate}%</td>
                            <td>{row.productivity_actions}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
                <PageControls
                  meta={dashboard.meta}
                  label="Report breakdown pages"
                  change={(nextPage) => setFilters((f) => ({ ...f, page: nextPage }))}
                />
              </section>

              {drillEntity && (
                <section className={styles.panel} aria-label="Drill-down records">
                  <div className={styles.panelHead}>
                    <h3>Drill-down: {drillEntity}</h3>
                    <button type="button" className={styles.secondaryBtn} onClick={() => setDrillEntity(null)}>
                      Close drill-down
                    </button>
                  </div>
                  {drillLoading ? (
                    <p className={styles.notice}>Loading drill-down records…</p>
                  ) : drillRows.length === 0 ? (
                    <p className={styles.notice}>No matching {drillEntity} records.</p>
                  ) : (
                    <div className={styles.tableWrap}>
                      <table>
                        <thead>
                          <tr>
                            {Object.keys(drillRows[0]).slice(0, 8).map((k) => (
                              <th key={k}>{k}</th>
                            ))}
                          </tr>
                        </thead>
                        <tbody>
                          {drillRows.map((row, idx) => (
                            <tr key={String(row.id ?? idx)}>
                              {Object.keys(drillRows[0]).slice(0, 8).map((k) => (
                                <td key={k}>{row[k] === null || row[k] === undefined ? "—" : String(row[k])}</td>
                              ))}
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                  <PageControls meta={drillMeta} label="Drill-down pages" change={setDrillPage} />
                </section>
              )}
            </>
          )}
        </>
      )}

      {tab === "reconciliation" && canGovernance && (
        <>
          <section className={styles.panel}>
            <div className={styles.panelHead}>
              <h2>Rollups & Immutable Snapshots</h2>
              <div className={styles.actions}>
                <button type="button" className={styles.secondaryBtn} onClick={() => void triggerRollupRebuild()}>
                  <RefreshCw size={14} aria-hidden="true" /> Rebuild rollups
                </button>
                <button type="button" className={styles.primaryBtn} onClick={() => void triggerSnapshot()}>
                  Create snapshot
                </button>
              </div>
            </div>
            <p className={styles.notice}>
              Live inbound calls & automated call recordings remain disabled in Tier 3; usage & billing reconciliation compares internal outbound records against ingested provider usage records without inventing provider costs.
            </p>
            <div className={styles.tableWrap}>
              <table>
                <thead>
                  <tr>
                    <th>Type</th>
                    <th>Period</th>
                    <th>Rev</th>
                    <th>Hash</th>
                    <th>Created</th>
                  </tr>
                </thead>
                <tbody>
                  {(snapshotData?.snapshots ?? []).map((s) => (
                    <tr key={s.id}>
                      <td>{s.snapshot_type}</td>
                      <td>{s.period_from} → {s.period_to}</td>
                      <td>v{s.revision}</td>
                      <td>{s.immutable_hash.slice(0, 16)}…</td>
                      <td>{s.created_at}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>

          <section className={styles.panel}>
            <div className={styles.panelHead}>
              <h3>Usage Reconciliation</h3>
              <button type="button" className={styles.primaryBtn} onClick={() => void triggerUsageRecon()}>
                Run usage reconciliation
              </button>
            </div>
            {usageRows.length === 0 ? (
              <p className={styles.notice}>No usage reconciliation rows recorded yet.</p>
            ) : (
              <div className={styles.tableWrap}>
                <table>
                  <thead>
                    <tr>
                      <th>Provider Call</th>
                      <th>Discrepancy</th>
                      <th>Internal (s)</th>
                      <th>Provider (s)</th>
                      <th>Calc Cost</th>
                      <th>Provider Cost</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {usageRows.map((u) => (
                      <tr key={u.id}>
                        <td>{u.provider_call_id ?? u.call_session_id ?? "—"}</td>
                        <td>{u.discrepancy_type}</td>
                        <td>{u.internal_duration_seconds ?? "—"}</td>
                        <td>{u.provider_duration_seconds ?? "—"}</td>
                        <td>{u.calculated_cost ?? "—"}</td>
                        <td>{u.provider_cost ?? "—"}</td>
                        <td>{u.resolution_status}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>

          <section className={styles.panel}>
            <div className={styles.panelHead}>
              <h3>Billing Reconciliation & Rate Cards</h3>
            </div>
            <div className={styles.filters}>
              <label className={styles.field}>
                Provider
                <input value={rateProvider} onChange={(e) => setRateProvider(e.target.value)} />
              </label>
              <label className={styles.field}>
                Account key
                <input value={rateAccountKey} onChange={(e) => setRateAccountKey(e.target.value)} />
              </label>
              <label className={styles.field}>
                Category
                <select value={rateCategory} onChange={(e) => setRateCategory(e.target.value as "outbound_voice" | "inbound_voice" | "connected_minute")}>
                  <option value="outbound_voice">outbound_voice</option>
                  <option value="inbound_voice">inbound_voice</option>
                  <option value="connected_minute">connected_minute</option>
                </select>
              </label>
              <label className={styles.field}>
                Rate / min
                <input type="number" step="0.01" value={ratePerMin} onChange={(e) => setRatePerMin(e.target.value)} />
              </label>
              <label className={styles.field}>
                Provider reported amount (optional)
                <input type="number" step="0.01" value={reportedAmount} onChange={(e) => setReportedAmount(e.target.value)} placeholder="Leave blank if unavailable" />
              </label>
              <button type="button" className={styles.primaryBtn} onClick={() => void saveRateAndReconcileBilling()}>
                Save rate & Reconcile
              </button>
            </div>
            {(billingData?.reconciliations ?? []).length > 0 && (
              <div className={styles.tableWrap}>
                <table>
                  <thead>
                    <tr>
                      <th>Period</th>
                      <th>Category</th>
                      <th>Qty (min)</th>
                      <th>Basis</th>
                      <th>Calculated</th>
                      <th>Provider</th>
                      <th>Variance</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {billingData?.reconciliations.map((b) => (
                      <tr key={b.id}>
                        <td>{b.billing_period_start} → {b.billing_period_end}</td>
                        <td>{b.usage_category}</td>
                        <td>{b.quantity}</td>
                        <td>{b.cost_basis}</td>
                        <td>{b.calculated_amount}</td>
                        <td>{b.provider_reported_amount ?? "—"}</td>
                        <td>{b.variance ?? "—"}</td>
                        <td>{b.status}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      )}

      {tab === "exports" && (
        <section className={styles.panel}>
          <div className={styles.panelHead}>
            <h2>Scoped Report Exports</h2>
            <button type="button" className={styles.secondaryBtn} onClick={() => void loadTab()}>
              <RefreshCw size={14} aria-hidden="true" /> Refresh
            </button>
          </div>
          {exportsList.length === 0 ? (
            <p className={styles.notice}>No export requests yet. Request CSV or XLSX from any reporting dashboard.</p>
          ) : (
            <div className={styles.tableWrap}>
              <table>
                <thead>
                  <tr>
                    <th>Dashboard</th>
                    <th>Format</th>
                    <th>Status</th>
                    <th>Rows</th>
                    <th>Expires</th>
                    <th>Download</th>
                  </tr>
                </thead>
                <tbody>
                  {exportsList.map((ex) => (
                    <tr key={ex.id}>
                      <td>{ex.dashboard_type}</td>
                      <td>{ex.format.toUpperCase()}</td>
                      <td>{ex.status}</td>
                      <td>{ex.row_count}</td>
                      <td>{ex.expires_at ?? "—"}</td>
                      <td>
                        {ex.status === "completed" ? (
                          <a className={styles.secondaryBtn} href={`/api/v1/reports/exports/${ex.id}/download`}>
                            Download
                          </a>
                        ) : (
                          <span>—</span>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      )}
    </div>
  );
}
