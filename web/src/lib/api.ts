import type { components, operations } from "./api-schema";

export const pagesPreview = process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true";

type ApiErrorPayload = components["schemas"]["ApiError"];
export type EmployeeSession = components["schemas"]["EmployeeSession"];
export type DirectoryPage = components["schemas"]["DirectoryPage"];
export type WorkspaceDashboard = components["schemas"]["WorkspaceDashboard"];
export type DirectoryMember = components["schemas"]["DirectoryMember"];
export type Role = components["schemas"]["Role"];
export type EmployeeChanges = components["schemas"]["EmployeeChanges"];
export type ManagedEmployee = components["schemas"]["ManagedEmployee"];
export type WorkforceOptions = components["schemas"]["WorkforceOptions"];
export type Structure = components["schemas"]["OrganizationStructure"];
export type StructureItem = components["schemas"]["StructureItem"];
export type StructureKind = components["schemas"]["StructureKind"];
export type Administrator = components["schemas"]["SuperAdministrator"];
export type Pagination = components["schemas"]["Pagination"];
export type PageResult<T> = { data: T[]; meta: Pagination };
export type AuditEntry = components["schemas"]["PrivilegedAuditEntry"];
export type CrmContact = components["schemas"]["CrmContact"];
export type CrmContactProfile = components["schemas"]["CrmContactProfile"];
export type CrmLeadProfile = components["schemas"]["CrmLeadProfile"];
export type CrmIntake = components["schemas"]["CrmIntake"];
export type CrmCatalogItem = components["schemas"]["CrmCatalogItem"];
export type CrmCatalogKind = components["schemas"]["CrmCatalogKind"];
export type CrmCatalogOptions = components["schemas"]["CrmCatalogOptions"];
export type CrmEffectiveCatalog = components["schemas"]["CrmEffectiveCatalog"];
export type CrmAttribution = components["schemas"]["CrmAttribution"];
export type CrmImportBatch = components["schemas"]["CrmImportBatch"];
export type CrmImportRow = components["schemas"]["CrmImportRow"];
export type CrmQueueLead = components["schemas"]["CrmQueueLead"];
export type CrmAssignmentOwner = components["schemas"]["CrmAssignmentOwner"];
export type CrmAssignmentEvent = components["schemas"]["CrmAssignmentEvent"];
export type PrivacyRequest = components["schemas"]["PrivacyRequest"];
export type PrivacyRequestDetail = components["schemas"]["PrivacyRequestDetail"];
export type PrivacyKind = components["schemas"]["PrivacyKind"];
export type ContactPreferences = components["schemas"]["ContactPreferences"];
export type ReadinessReport = components["schemas"]["ReadinessReport"];
export type ReadinessRun = components["schemas"]["ReadinessRun"];
export type SecretReference = components["schemas"]["SecretReference"];
export type ReleaseApproval = components["schemas"]["ReleaseApproval"];
export type CallSession = components["schemas"]["CallSession"];
export type CallSessionDetail = components["schemas"]["CallSessionDetail"];
export type CallLeg = components["schemas"]["CallLeg"];
export type ProviderInboxItem = components["schemas"]["ProviderInboxItem"];
export type AdmissionContext = components["schemas"]["AdmissionContext"] & {
  public_caller_id?: string | null;
};
export type CallDispositionItem = components["schemas"]["CallDispositionItem"];
export type TelephonyTask = components["schemas"]["TelephonyTask"];
export type CallsPage = operations["listCalls"]["responses"][200]["content"]["application/json"];
export type CrmImportPreview = CrmImportBatch & { replayed: boolean };
export type OrganizationBulkSetupBatch = components["schemas"]["OrganizationBulkSetupBatch"];
export type OrganizationBulkSetupRow = components["schemas"]["OrganizationBulkSetupRow"];
export type OrganizationBulkSetupPreview = OrganizationBulkSetupBatch & { replayed: boolean };
export type OrganizationBulkSetupInvitation = components["schemas"]["OrganizationBulkSetupInvitation"];
export type OrganizationBulkSetupCommitResult = OrganizationBulkSetupBatch & {
  replayed: boolean;
  invitations?: OrganizationBulkSetupInvitation[];
};
export type NotificationItem = {
  id: string;
  organization_id: string;
  branch_id: string | null;
  recipient_employee_id: string;
  recipient_name?: string | null;
  recipient_role?: Role | null;
  sender_employee_id?: string | null;
  sender_name?: string | null;
  sender_role?: Role | null;
  sender_branch_name?: string | null;
  thread_key?: string | null;
  category: string;
  title: string;
  body: string;
  action_url: string | null;
  metadata: Record<string, unknown> | null;
  status: "pending" | "delivered" | "read" | "acknowledged" | "failed" | "escalated" | "cancelled";
  delivered_at: string | null;
  read_at: string | null;
  acknowledged_at: string | null;
  expires_at: string | null;
  retry_attempts: number;
  max_retries: number;
  next_retry_at: string | null;
  related_type: string | null;
  related_id: string | null;
  created_at: string;
  updated_at: string;
};
export type NotificationRecipient = {
  id: string;
  name: string;
  role: Role;
  branch_id: string | null;
  branch_name: string | null;
  team_id: string | null;
  team_name: string | null;
  extension: string | null;
  fcm_ready: boolean;
};
export type FcmConfig = {
  enabled: boolean;
  server_configured: boolean;
  vapid_configured: boolean;
  project_id: string;
  messaging_sender_id: string | null;
  app_id: string | null;
  vapid_key: string | null;
  active_devices: number;
};
export type SendMessagePayload = {
  recipient_employee_ids: string[];
  title: string;
  body: string;
  reply_to_id?: string | null;
  thread_key?: string | null;
  action_url?: string | null;
};
export type SendMessageResult = {
  thread_key: string;
  sent_count: number;
  fcm_dispatched: number;
  fcm_delivered: number;
  notifications: NotificationItem[];
};
export type DeliveryLog = {
  id: string;
  channel: string;
  status: string;
  error_message: string | null;
  attempt_number: number;
  attempted_at: string;
  next_attempt_at: string | null;
};
export type ScheduleItem = {
  id: string;
  organization_id: string;
  branch_id: string | null;
  recipient_employee_id: string | null;
  timezone: string | null;
  next_run_at: string | null;
  last_run_at: string | null;
  title: string;
  schedule_type: "one_time" | "daily" | "weekly" | "monthly" | "cron";
  cron_expression: string | null;
  starts_at: string;
  ends_at: string | null;
  recurrence_rules: Record<string, unknown> | null;
  notification_category: string;
  notification_template: { title?: string; body?: string } | null;
  status: "active" | "paused" | "completed" | "cancelled";
  retry_policy: RetryPolicy;
  escalation_rules: {
    after_minutes?: number;
    levels?: { role: string; delay_minutes: number }[];
  } | null;
  created_by_employee_id: string;
  created_at: string;
  updated_at: string;
};
export type RetryPolicy = {
  max_attempts: number;
  backoff_type: "linear" | "exponential" | "fixed";
  initial_delay_seconds: number;
  max_delay_seconds?: number | null;
  jitter_percent?: number;
  retry_on_statuses?: string[];
};
export type CalendarEvent = {
  id: string;
  schedule_id: string;
  title: string;
  start: string;
  end: string;
  allDay: boolean;
  resource: { type: string; category: string; timezone: string; delivery: "planned" | "delivered" };
};
export type DeliveryOperations = {
  counts: { failed_notifications: number; stalled_schedules: number; pending_retries: number };
  consistency: { sla_before_due: number; stale_task_reminders: number; inbox_without_delivery_log: number };
  channels: string[];
  failed_notifications: { notification_key: string; title: string; recipient_employee_id: string; retry_attempts: number; max_retries: number; next_retry_at: string | null; updated_at: string }[];
  stalled_schedules: { schedule_key: string; title: string; next_run_at: string; recipient_employee_id: string | null }[];
  workers: { job: string; last_started_at: string | null; last_completed_at: string | null; last_failed_at: string | null; failure_count: number; last_error_type: string | null }[];
};
export type Tier4Proof = { environment: string; latest_run: null | { id: string; environment: string; status: "ready" | "blocked"; checked_at: string; checks: { name: string; passed: boolean; observed: string | number }[] } };
export type ScheduleCreatePayload = {
  title: string;
  schedule_type: "one_time" | "daily" | "weekly" | "monthly";
  recipient_employee_id: string;
  cron_expression?: string;
  starts_at: string;
  ends_at?: string;
  notification_category: string;
  notification_template?: { title?: string; body?: string };
  retry_policy: RetryPolicy;
  escalation_rules?: {
    after_minutes?: number;
    levels?: { role: string; delay_minutes: number }[];
  };
  recurrence_rules?: Record<string, unknown>;
};
export type ScheduleUpdatePayload = {
  title?: string;
  status?: "active" | "paused" | "cancelled";
  ends_at?: string | null;
  starts_at?: string;
  recipient_employee_id?: string;
  notification_template?: { title: string; body: string };
};
export type WorkflowPolicy = {
  id: string;
  organization_id: string;
  branch_id: string | null;
  kind: "lead_follow_up" | "follow_up" | "missed_call_callback";
  due_after_minutes: number;
  sla_after_minutes: number;
  reminder_before_minutes: number | null;
  assignment_mode: "manual" | "round_robin";
};
export type WorkflowTask = Omit<TelephonyTask, "kind"> & { kind: WorkflowPolicy["kind"] };

export type EmployeeAvailabilityStatus = "available" | "on_call" | "wrap_up" | "break" | "offline";

export type TelephonySettings = {
  organization_id: string;
  provider: "fake" | "exotel";
  incoming_number: string | null;
  outgoing_number: string | null;
  exotel_subdomain: string | null;
  exotel_account_sid: string | null;
  exotel_credentials_configured: boolean;
  exotel_credentials_source: "database" | "environment" | "none";
  webhook_secret_configured: boolean;
  allow_manual_dial: boolean;
  limits: {
    account_max_concurrency: number;
    reserved_inbound_headroom: number;
    branch_max_concurrency: number;
    employee_per_minute: number;
    employee_daily_calls: number;
    customer_daily_calls: number;
    organization_daily_calls: number;
  };
  contact_windows: {
    enforce: boolean;
    start_hour: number;
    end_hour: number;
  };
  revision: number;
  updated_at: string | null;
};

export type TelephonySettingsUpdate = {
  provider: "fake" | "exotel";
  incoming_number: string;
  outgoing_number: string;
  exotel_subdomain?: string;
  exotel_account_sid?: string | null;
  exotel_api_key?: string | null;
  exotel_api_token?: string | null;
  webhook_secret?: string | null;
  allow_manual_dial: boolean;
  account_max_concurrency: number;
  reserved_inbound_headroom: number;
  branch_max_concurrency: number;
  employee_per_minute: number;
  employee_daily_calls: number;
  customer_daily_calls: number;
  organization_daily_calls: number;
  enforce_contact_windows: boolean;
  contact_window_start: number;
  contact_window_end: number;
  revision?: number;
  reason: string;
};

export type AvailabilityMember = {
  employee_id: string;
  name: string;
  role: string;
  branch_id: string | null;
  branch_name: string | null;
  team_id: string | null;
  team_name: string | null;
  extension: string | null;
  status: EmployeeAvailabilityStatus;
  stored_status: EmployeeAvailabilityStatus;
  on_call: boolean;
  stale: boolean;
  heartbeat_at: string | null;
  pending_dispositions: number;
  endpoint_configured: boolean;
  routable: boolean;
};

export type TrafficBranchSummary = {
  branch_id: string;
  branch_name: string;
  active_outbound: number;
  active_inbound: number;
  active_calls: number;
  branch_max_concurrency: number;
  available_agents: number;
  on_call_agents: number;
  wrap_up_agents: number;
  break_agents: number;
  offline_agents: number;
};

export type AvailabilityOverview = {
  my_availability: AvailabilityMember;
  traffic: {
    provider: "fake" | "exotel";
    incoming_number: string | null;
    outgoing_number: string | null;
    account_max_concurrency: number;
    reserved_inbound_headroom: number;
    outbound_ceiling: number;
    outbound_capacity: number;
    active_calls: number;
    active_inbound: number;
    active_outbound: number;
    inbound_headroom_free: number;
    outbound_slots_free: number;
    branch_max_concurrency: number;
    branches: TrafficBranchSummary[];
  };
  roster: AvailabilityMember[];
  snapshot: {
    generated_at: string;
    ttl_seconds: number;
    branch_count: number;
    employee_count: number;
  };
};

export type AdmissionContextView = AdmissionContext & {
  provider?: "fake" | "exotel";
  incoming_number?: string;
  outgoing_number?: string;
  allow_manual_dial?: boolean;
  limits?: TelephonySettings["limits"];
  contact_windows?: TelephonySettings["contact_windows"];
};

type OpenSession = operations["openDemoSession"]["requestBody"]["content"]["application/json"];
type Capabilities = operations["capabilities"]["responses"][200]["content"]["application/json"];
type CurrentEmployee = operations["currentEmployee"]["responses"][200]["content"]["application/json"];
type Body<K extends keyof operations> = operations[K] extends {
  requestBody: { content: { "application/json": infer T } };
} ? T : never;
type Data<K extends keyof operations, Status extends number = 200> = operations[K] extends {
  responses: Record<Status, { content: { "application/json": { data: infer T } } }>;
} ? T : never;

export type LoginState = Data<"signIn">["state"];
export type FirebaseIdentityState = Data<"openFirebaseSession">["state"];
export type EmployeeDetails = Data<"employeeDetails">;

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: ApiErrorPayload["code"],
    message: string,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");
  const unavailable = "The Laravel API is not running. Start the local stack on port 8080, or set MY_CONNECT_API_PROXY to your API URL and restart the frontend.";
  let response: Response;
  try {
    response = pagesPreview
      ? await (await import("./pages-preview")).previewResponse(path, options)
      : await fetch(path, { ...options, headers, credentials: "same-origin", cache: "no-store" });
  } catch (cause) {
    if (cause instanceof Error && cause.name === "AbortError") throw cause;
    throw new ApiError(503, "INTERNAL_ERROR", unavailable);
  }
  if (response.status === 204) return undefined as T;
  if (!response.ok) {
    const body = await response.json().catch(() => null) as { error?: ApiErrorPayload } | null;
    throw new ApiError(
      response.status,
      body?.error?.code ?? "INTERNAL_ERROR",
      Object.values(body?.error?.fields ?? {})[0]?.[0] ?? body?.error?.message
        ?? (response.status === 404 || response.status >= 500 ? unavailable : "The workspace service is unavailable."),
    );
  }
  const body = await response.text();
  return (body ? JSON.parse(body) : undefined) as T;
}

async function csrfHeaders(): Promise<Headers> {
  if (pagesPreview) return new Headers();
  await request<void>("/sanctum/csrf-cookie");
  const cookie = document.cookie.split("; ").find((value) => value.startsWith("XSRF-TOKEN="));
  if (!cookie) throw new Error("The session cookie is unavailable. Reopen the workspace and try again.");
  return new Headers({ "X-XSRF-TOKEN": decodeURIComponent(cookie.slice("XSRF-TOKEN=".length)) });
}

async function mutate<T>(path: string, body?: unknown, method = "POST"): Promise<T> {
  const headers = await csrfHeaders();
  if (body !== undefined) headers.set("Content-Type", "application/json");
  return request<T>(path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
}

async function upload<T>(path: string, body: FormData): Promise<T> {
  const headers = await csrfHeaders();
  return request<T>(path, { method: "POST", headers, body });
}

const identityPath = "/api/v1/identity/";
const workforcePath = "/api/v1/workforce/";
const employeePath = (id: string) => workforcePath + "employees/" + encodeURIComponent(id);
const organizationPath = "/api/v1/organization";
const governancePath = "/api/v1/governance/";
const administratorPath = (id: string) => governancePath + "administrators/" + encodeURIComponent(id);

export const api = {
  async dashboard(signal: AbortSignal) {
    return (await request<{ data: WorkspaceDashboard }>("/api/v1/dashboard", { signal })).data;
  },
  async crmCatalog(branch: string, fromStage?: string) {
    const params = new URLSearchParams({ branch_id: branch });
    if (fromStage) params.set("from_stage_id", fromStage);
    return (await request<{ data: CrmEffectiveCatalog }>("/api/v1/crm/catalog?" + params)).data;
  },
  async crmCatalogSettings(branch: string) {
    const query = branch ? "?" + new URLSearchParams({ branch_id: branch }) : "";
    return (await request<{ data: CrmCatalogItem[] }>("/api/v1/crm/catalog-settings" + query)).data;
  },
  createCatalogItem(payload: Body<"crmCreateCatalogItem">) {
    return mutate<{ data: Data<"crmCreateCatalogItem", 201> }>("/api/v1/crm/catalog-settings", payload);
  },
  updateCatalogItem(id: string, payload: Body<"crmUpdateCatalogItem">) {
    return mutate<{ data: Data<"crmUpdateCatalogItem"> }>("/api/v1/crm/catalog-settings/" + encodeURIComponent(id), payload, "PATCH");
  },
  changeAttribution(id: string, payload: Body<"crmChangeAttribution">) {
    return mutate<{ data: Data<"crmChangeAttribution"> }>("/api/v1/crm/leads/" + encodeURIComponent(id) + "/attribution", payload, "PATCH");
  },
  contacts(page: number, q: string) {
    return request<PageResult<CrmContact>>("/api/v1/crm/contacts?" + new URLSearchParams({ page: String(page), q }));
  },
  async contact(id: string, page: number) {
    return (await request<{ data: CrmContactProfile }>("/api/v1/crm/contacts/" + encodeURIComponent(id) + "?page=" + page)).data;
  },
  async lead(id: string, page: number) {
    return (await request<{ data: CrmLeadProfile }>("/api/v1/crm/leads/" + encodeURIComponent(id) + "?page=" + page)).data;
  },
  owners(branch: string, page: number, q: string) {
    return request<PageResult<components["schemas"]["CrmOwner"]>>("/api/v1/crm/owners?" + new URLSearchParams({ branch_id: branch, page: String(page), q }));
  },
  async intake(payload: CrmIntake) {
    return (await mutate<{ data: Data<"crmIntake", 201> }>("/api/v1/crm/leads", payload)).data;
  },
  imports(page = 1, branch = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (branch) query.set("branch_id", branch);
    return request<PageResult<CrmImportBatch>>("/api/v1/crm/imports?" + query);
  },
  async importPreview(form: FormData) {
    return (await upload<{ data: CrmImportPreview }>("/api/v1/crm/imports", form)).data;
  },
  async importBatch(id: string) {
    return (await request<{ data: CrmImportBatch & { expired: boolean } }>("/api/v1/crm/imports/" + encodeURIComponent(id))).data;
  },
  importRows(id: string, page: number) {
    return request<PageResult<CrmImportRow>>("/api/v1/crm/imports/" + encodeURIComponent(id) + "/rows?page=" + page);
  },
  importErrorsUrl(id: string) {
    return "/api/v1/crm/imports/" + encodeURIComponent(id) + "/errors";
  },
  async importCommit(id: string) {
    return (await mutate<{ data: CrmImportPreview & components["schemas"]["CrmImportResult"] }>(
      "/api/v1/crm/imports/" + encodeURIComponent(id) + "/commit", undefined)).data;
  },
  queue(page = 1, branch = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (branch) query.set("branch_id", branch);
    return request<PageResult<CrmQueueLead>>("/api/v1/crm/queues?" + query);
  },
  async assignmentOwners(branch: string, team = "") {
    const query = new URLSearchParams({ branch_id: branch });
    if (team) query.set("team_id", team);
    return (await request<{ data: CrmAssignmentOwner[] }>("/api/v1/crm/assignment-owners?" + query)).data;
  },
  async assign(payload: Body<"crmAssign">) {
    return (await mutate<{ data: Data<"crmAssign"> }>("/api/v1/crm/assignments", payload)).data;
  },
  async assignRoundRobin(payload: Body<"crmAssignRoundRobin">) {
    return (await mutate<{ data: Data<"crmAssignRoundRobin"> }>("/api/v1/crm/assignments/round-robin", payload)).data;
  },
  async leadAssignments(id: string) {
    return (await request<{ data: CrmAssignmentEvent[] }>("/api/v1/crm/leads/" + encodeURIComponent(id) + "/assignments")).data;
  },
  privacyRequests(page = 1, status = "", kind = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (status) query.set("status", status);
    if (kind) query.set("kind", kind);
    return request<PageResult<PrivacyRequest>>("/api/v1/privacy/requests?" + query);
  },
  async privacyRequest(id: string) {
    return (await request<{ data: PrivacyRequestDetail }>("/api/v1/privacy/requests/" + encodeURIComponent(id))).data;
  },
  async createPrivacyRequest(payload: Body<"privacyRequestCreate">) {
    return (await mutate<{ data: Data<"privacyRequestCreate", 201> }>("/api/v1/privacy/requests", payload)).data;
  },
  async transitionPrivacy(id: string, payload: Body<"privacyRequestTransition">) {
    return (await mutate<{ data: Data<"privacyRequestTransition"> }>("/api/v1/privacy/requests/" + encodeURIComponent(id), payload, "PATCH")).data;
  },
  async fulfilPrivacy(id: string, payload: Body<"privacyRequestFulfil">) {
    return (await mutate<{ data: Data<"privacyRequestFulfil"> }>("/api/v1/privacy/requests/" + encodeURIComponent(id) + "/fulfil", payload)).data;
  },
  async contactPreferences(id: string) {
    return (await request<{ data: ContactPreferences }>("/api/v1/privacy/contacts/" + encodeURIComponent(id) + "/preferences")).data;
  },
  async saveContactPreference(id: string, payload: Body<"contactPreferenceSave">) {
    return (await mutate<{ data: Data<"contactPreferenceSave"> }>("/api/v1/privacy/contacts/" + encodeURIComponent(id) + "/preferences", payload, "PUT")).data;
  },
  async readinessReport() {
    return (await request<{ data: ReadinessReport }>("/api/v1/readiness")).data;
  },
  async runReadiness() {
    return (await mutate<{ data: Data<"readinessRun", 201> }>("/api/v1/readiness/runs")).data;
  },
  async recordApproval(payload: Body<"readinessApproval">) {
    return (await mutate<{ data: Data<"readinessApproval", 201> }>("/api/v1/readiness/approvals", payload)).data;
  },
  addLeadNote(id: string, payload: Body<"crmNote">) {
    return mutate<{ data: Data<"crmNote"> }>("/api/v1/crm/leads/" + encodeURIComponent(id) + "/notes", payload);
  },
  async structure() {
    return (await request<{ data: Structure }>(organizationPath)).data;
  },
  organizationBulkSetupTemplateUrl(format: "csv" | "xlsx" = "xlsx") {
    return organizationPath + "/bulk-setup/template?" + new URLSearchParams({ format });
  },
  organizationBulkSetupBatches(page = 1) {
    return request<PageResult<OrganizationBulkSetupBatch>>(organizationPath + "/bulk-setup?" + new URLSearchParams({ page: String(page) }));
  },
  async organizationBulkSetupPreview(form: FormData) {
    return (await upload<{ data: OrganizationBulkSetupPreview }>(organizationPath + "/bulk-setup", form)).data;
  },
  async organizationBulkSetupBatch(id: string) {
    return (await request<{ data: OrganizationBulkSetupBatch & { expired: boolean } }>(organizationPath + "/bulk-setup/" + encodeURIComponent(id))).data;
  },
  organizationBulkSetupRows(id: string, page = 1) {
    return request<PageResult<OrganizationBulkSetupRow>>(organizationPath + "/bulk-setup/" + encodeURIComponent(id) + "/rows?" + new URLSearchParams({ page: String(page) }));
  },
  async organizationBulkSetupCommit(id: string) {
    return (await mutate<{ data: OrganizationBulkSetupCommitResult }>(organizationPath + "/bulk-setup/" + encodeURIComponent(id) + "/commit")).data;
  },
  updateOrganization(payload: Body<"updateOrganization">) {
    return mutate<void>(organizationPath, payload, "PATCH");
  },
  createItem(kind: StructureKind, payload: Body<"createStructureItem">) {
    return mutate<{ data: { id: string } }>(organizationPath + "/" + kind, payload);
  },
  updateItem(kind: StructureKind, id: string, payload: Body<"updateStructureItem">) {
    return mutate<void>(organizationPath + "/" + kind + "/" + encodeURIComponent(id), payload, "PATCH");
  },
  deleteItem(kind: StructureKind, id: string, payload: Body<"deleteStructureItem">) {
    return mutate<void>(organizationPath + "/" + kind + "/" + encodeURIComponent(id), payload, "DELETE");
  },
  administrators(page = 1) {
    return request<PageResult<Administrator>>(governancePath + "administrators?page=" + page);
  },
  async inviteAdministrator(payload: Body<"inviteSuperAdministrator">) {
    return (await mutate<{ data: Data<"inviteSuperAdministrator", 201> }>(governancePath + "administrators", payload)).data;
  },
  async resendAdministrator(id: string, reason: string) {
    return (await mutate<{ data: Data<"resendSuperAdministratorInvitation", 202> }>(administratorPath(id) + "/resend", { reason })).data;
  },
  deactivateAdministrator(id: string, payload: Body<"deactivateSuperAdministrator">) {
    return mutate<void>(administratorPath(id) + "/deactivate", payload);
  },
  audit(page = 1, employee = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (employee) query.set("target_employee_id", employee);
    return request<PageResult<AuditEntry>>(governancePath + "audit?" + query);
  },
  async capabilities() {
    return (await request<Capabilities>("/api/v1/capabilities")).data;
  },
  calls(page = 1, state = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (state) query.set("state", state);
    return request<CallsPage>("/api/v1/telephony/calls?" + query);
  },
  async call(id: string) {
    return (await request<{ data: CallSessionDetail }>("/api/v1/telephony/calls/" + encodeURIComponent(id))).data;
  },
  async abortCall(id: string) {
    return (await mutate<{ data: CallSessionDetail }>("/api/v1/telephony/calls/" + encodeURIComponent(id) + "/abort")).data;
  },
  async deleteCall(id: string) {
    return mutate<void>("/api/v1/telephony/calls/" + encodeURIComponent(id), undefined, "DELETE");
  },
  async initiateCall(payload: Body<"initiateCall">) {
    return mutate<{ data: CallSessionDetail; replayed: boolean }>("/api/v1/telephony/calls", payload);
  },
  async simulateCallEvent(id: string, payload: Body<"simulateCallEvent">) {
    return mutate<{ data: CallSessionDetail; ingest: { status: string; inbox_id: string | null; event_type: string } }>(
      "/api/v1/telephony/calls/" + encodeURIComponent(id) + "/events",
      payload,
    );
  },
  async resolveCallDisposition(id: string, payload: Body<"resolveCallDisposition">) {
    return mutate<{ data: CallSessionDetail; replayed: boolean }>(
      "/api/v1/telephony/calls/" + encodeURIComponent(id) + "/disposition",
      payload,
    );
  },
  async telephonyAdmissionContext() {
    return (await request<{ data: AdmissionContextView }>("/api/v1/telephony/admission-context")).data;
  },
  async telephonySettings() {
    return (await request<{ data: TelephonySettings }>("/api/v1/telephony/settings")).data;
  },
  async updateTelephonySettings(payload: TelephonySettingsUpdate) {
    return (await mutate<{ data: TelephonySettings }>("/api/v1/telephony/settings", payload, "PUT")).data;
  },
  async telephonyAvailability(filters: { branch_id?: string; status?: string } = {}) {
    const query = new URLSearchParams();
    if (filters.branch_id) query.set("branch_id", filters.branch_id);
    if (filters.status) query.set("status", filters.status);
    const suffix = query.toString();
    return (await request<{ data: AvailabilityOverview }>("/api/v1/telephony/availability" + (suffix ? "?" + suffix : ""))).data;
  },
  async updateTelephonyAvailability(payload: { status?: "available" | "wrap_up" | "break" | "offline"; heartbeat_only?: boolean }) {
    return (await mutate<{ data: AvailabilityMember }>("/api/v1/telephony/availability", payload, "PUT")).data;
  },
  async updateTelephonyEndpoint(payload: Body<"updateTelephonyEndpoint">) {
    return (await mutate<{ data: AdmissionContext }>("/api/v1/telephony/endpoint", payload, "PUT")).data;
  },
  pendingDispositions(page = 1, includeCompleted = false) {
    const query = new URLSearchParams({ page: String(page) });
    if (includeCompleted) query.set("include_completed", "1");
    return request<PageResult<CallDispositionItem>>("/api/v1/telephony/dispositions/pending?" + query);
  },
  async correctDisposition(id: string, payload: Body<"correctCallDisposition">) {
    return (await mutate<{ data: CallSessionDetail }>(
      "/api/v1/telephony/dispositions/" + encodeURIComponent(id) + "/correct",
      payload,
    )).data;
  },
  telephonyTasks(page = 1, status = "", overdue = false) {
    const query = new URLSearchParams({ page: String(page) });
    if (status) query.set("status", status);
    if (overdue) query.set("overdue", "1");
    return request<PageResult<TelephonyTask>>("/api/v1/telephony/tasks?" + query);
  },
  async updateTelephonyTask(id: string, payload: Body<"updateTelephonyTask">) {
    return (await mutate<{ data: TelephonyTask }>(
      "/api/v1/telephony/tasks/" + encodeURIComponent(id),
      payload,
      "PATCH",
    )).data;
  },
  async placeTaskCallback(id: string, requestId: string) {
    return mutate<{ data: CallSessionDetail; replayed: boolean }>(
      "/api/v1/telephony/tasks/" + encodeURIComponent(id) + "/call",
      { request_id: requestId },
    );
  },
  telephonyInbox(page = 1) {
    return request<PageResult<ProviderInboxItem>>("/api/v1/telephony/inbox?page=" + page);
  },
  async reconcileCalls() {
    return (await mutate<{ data: { checked: number; reconciled: number; uncertain: number } }>("/api/v1/telephony/reconcile")).data;
  },
  async notifications(page = 1, status = "", category = "", search = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (status) query.set("status", status);
    if (category) query.set("category", category);
    if (search) query.set("search", search);
    return request<{ data: NotificationItem[]; meta: Pagination }>("/api/v1/notifications?" + query);
  },

  async notificationSent(page = 1, search = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (search) query.set("search", search);
    return request<{ data: NotificationItem[]; meta: Pagination }>("/api/v1/notifications/sent?" + query);
  },

  async notificationRecipients(filters: { role?: string; branch_id?: string; q?: string } = {}) {
    const query = new URLSearchParams();
    if (filters.role) query.set("role", filters.role);
    if (filters.branch_id) query.set("branch_id", filters.branch_id);
    if (filters.q) query.set("q", filters.q);
    const suffix = query.toString();
    return (await request<{ data: NotificationRecipient[] }>("/api/v1/notifications/recipients" + (suffix ? "?" + suffix : ""))).data;
  },

  async sendMessage(payload: SendMessagePayload) {
    return (await mutate<{ data: SendMessageResult }>("/api/v1/notifications/messages", payload)).data;
  },

  async notificationThread(threadKey: string) {
    return (await request<{ data: NotificationItem[] }>("/api/v1/notifications/threads/" + encodeURIComponent(threadKey))).data;
  },

  async fcmConfig() {
    return (await request<{ data: FcmConfig }>("/api/v1/notifications/fcm/config")).data;
  },

  async registerFcmToken(payload: { token: string; platform?: "web" | "android" | "ios"; device_label?: string }) {
    return (await mutate<{ data: { id: string; platform: string; active_devices: number } }>("/api/v1/notifications/fcm/tokens", payload)).data;
  },

  async unregisterFcmToken(token?: string) {
    return (await mutate<{ data: { revoked: number } }>("/api/v1/notifications/fcm/tokens", token ? { token } : undefined, "DELETE")).data;
  },

  async notificationUnreadCount() {
    return (await request<{ data: { unread_count: number } }>("/api/v1/notifications/unread-count")).data;
  },

  async notificationShow(id: string) {
    return (await request<{ data: NotificationItem }>("/api/v1/notifications/" + encodeURIComponent(id))).data;
  },

  async notificationMarkRead(id: string) {
    return mutate<void>("/api/v1/notifications/" + encodeURIComponent(id) + "/read", undefined, "PATCH");
  },

  async notificationAcknowledge(id: string) {
    return mutate<void>("/api/v1/notifications/" + encodeURIComponent(id) + "/acknowledge", undefined, "PATCH");
  },

  async notificationCancel(id: string, reason: string) {
    return mutate<void>("/api/v1/notifications/" + encodeURIComponent(id) + "/cancel", { reason }, "POST");
  },

  async notificationDeliveryStatus(id: string) {
    return (await request<{ data: DeliveryLog[] }>("/api/v1/notifications/" + encodeURIComponent(id) + "/delivery-status")).data;
  },

  async schedules(page = 1, status = "") {
    const query = new URLSearchParams({ page: String(page) });
    if (status) query.set("status", status);
    return request<{ data: ScheduleItem[]; meta: Pagination }>("/api/v1/schedules?" + query);
  },
  async scheduleRecipients() {
    return (await request<{ data: { id: string; name: string; branch_id: string | null }[] }>("/api/v1/schedules/recipients")).data;
  },
  async scheduleContext() {
    return (await request<{ data: { timezone: string } }>("/api/v1/schedules/context")).data;
  },

  async scheduleCalendar(start?: string, end?: string) {
    const query = new URLSearchParams;
    if (start) query.set("start", start);
    if (end) query.set("end", end);
    return request<{ data: CalendarEvent[] }>("/api/v1/schedules/calendar?" + query);
  },
  async deliveryOperations() {
    return (await request<{ data: DeliveryOperations }>("/api/v1/workflow/delivery-status")).data;
  },
  async recoverDelivery(kind: "notification" | "schedule", id: string, reason: string) {
    return mutate<{ data: { id: string; status: string } }>("/api/v1/workflow/delivery-recovery", { kind, id, reason });
  },
  async tier4Proof() {
    return (await request<{ data: Tier4Proof }>("/api/v1/workflow/release-proof")).data;
  },
  async runTier4Proof() {
    return (await mutate<{ data: NonNullable<Tier4Proof["latest_run"]> }>("/api/v1/workflow/release-proof", {})).data;
  },

  async scheduleUpcoming(hours = 24) {
    return (await request<{ data: ScheduleItem[] }>("/api/v1/schedules/upcoming?hours=" + hours)).data;
  },

  async scheduleShow(id: string) {
    return (await request<{ data: ScheduleItem }>("/api/v1/schedules/" + encodeURIComponent(id))).data;
  },

  async scheduleCreate(payload: ScheduleCreatePayload) {
    return mutate<{ data: ScheduleItem }>("/api/v1/schedules", payload);
  },

  async scheduleUpdate(id: string, payload: Partial<ScheduleUpdatePayload>) {
    return (await mutate<{ data: ScheduleItem }>("/api/v1/schedules/" + encodeURIComponent(id), payload, "PATCH")).data;
  },
  workflowTasks(page = 1, filters: { status?: string; kind?: string; overdue?: boolean; branch_id?: string; team_id?: string; owner_id?: string } = {}) {
    const query = new URLSearchParams({ page: String(page) });
    for (const [key, value] of Object.entries(filters)) if (value) query.set(key, String(value));
    return request<PageResult<WorkflowTask>>("/api/v1/workflow/tasks?" + query);
  },
  async workflowPolicies() {
    return (await request<{ data: WorkflowPolicy[] }>("/api/v1/workflow/policies")).data;
  },
  async saveWorkflowPolicy(payload: Omit<WorkflowPolicy, "id" | "organization_id"> & { reason: string }) {
    return (await mutate<{ data: WorkflowPolicy }>("/api/v1/workflow/policies", payload, "PUT")).data;
  },
  async me() {
    return (await request<CurrentEmployee>("/api/v1/me")).data;
  },
  directory(page = 1) {
    return request<DirectoryPage>("/api/v1/workspace?" + new URLSearchParams({ page: String(page) }));
  },
  async openDemoSession(payload: OpenSession) {
    const headers = await csrfHeaders();
    headers.set("Content-Type", "application/json");
    await request<void>("/api/v1/demo/session", { method: "POST", headers, body: JSON.stringify(payload) });
  },
  async signOut() {
    await mutate<void>("/api/v1/session", undefined, "DELETE");
  },
  async register(payload: Body<"registerWorkspace">) {
    return (await mutate<{ data: Data<"registerWorkspace", 201> }>(identityPath + "register", payload)).data.state;
  },
  async firebaseSession(idToken: string) {
    return (await mutate<{ data: Data<"openFirebaseSession"> }>(identityPath + "firebase/session", { id_token: idToken })).data.state;
  },
  async acceptFirebaseInvitation(token: string, idToken: string) {
    return (await mutate<{ data: Data<"acceptFirebaseInvitation"> }>(identityPath + "firebase/accept-invitation", {
      token, id_token: idToken,
    })).data.state;
  },
  async login(payload: Body<"signIn">) {
    return (await mutate<{ data: Data<"signIn"> }>(identityPath + "login", payload)).data.state;
  },
  async challenge(payload: Body<"completeMfaChallenge">) {
    return (await mutate<{ data: Data<"completeMfaChallenge"> }>(identityPath + "mfa/challenge", payload)).data.state;
  },
  async beginEnrollment() {
    return (await mutate<{ data: Data<"beginMfaEnrollment"> }>(identityPath + "mfa/enrollment")).data;
  },
  async confirmEnrollment(code: string) {
    return (await mutate<{ data: Data<"confirmMfaEnrollment"> }>(identityPath + "mfa/confirmation", { code })).data;
  },
  activate(payload: Body<"acceptInvitation">) {
    return mutate<void>(identityPath + "accept-invitation", payload);
  },
  requestReset(email: string) {
    return mutate<void>(identityPath + "forgot-password", { email });
  },
  resetPassword(payload: Body<"resetPassword">) {
    return mutate<void>(identityPath + "reset-password", payload);
  },
  async workforceOptions() {
    return (await request<{ data: WorkforceOptions }>(workforcePath + "options")).data;
  },
  employees(page = 1) {
    type List = operations["listEmployees"]["responses"][200]["content"]["application/json"];
    return request<List>(workforcePath + "employees?" + new URLSearchParams({ page: String(page) }));
  },
  async employee(id: string) {
    return (await request<{ data: EmployeeDetails }>(employeePath(id))).data;
  },
  async inviteEmployee(payload: Body<"inviteEmployee">) {
    return (await mutate<{ data: Data<"inviteEmployee", 201> }>(workforcePath + "employees", payload)).data;
  },
  updateEmployee(id: string, payload: Body<"updateEmployee">) {
    return mutate<void>(employeePath(id), payload, "PATCH");
  },
  deactivateEmployee(id: string, revision: number, reason: string) {
    return mutate<void>(employeePath(id) + "/deactivate", { revision, reason });
  },
  async resendInvitation(id: string) {
    return (await mutate<{ data: Data<"resendEmployeeInvitation", 202> }>(employeePath(id) + "/resend")).data;
  },
};
