import type { components, operations } from "./api-schema";

type ApiErrorPayload = components["schemas"]["ApiError"];
export type EmployeeSession = components["schemas"]["EmployeeSession"];
export type DirectoryPage = components["schemas"]["DirectoryPage"];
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
  const response = await fetch(path, { ...options, headers, credentials: "same-origin", cache: "no-store" });
  if (response.status === 204 || response.status === 202) return undefined as T;
  if (!response.ok) {
    const body = await response.json().catch(() => null) as { error?: ApiErrorPayload } | null;
    throw new ApiError(
      response.status,
      body?.error?.code ?? "INTERNAL_ERROR",
      Object.values(body?.error?.fields ?? {})[0]?.[0] ?? body?.error?.message ?? "The workspace service is unavailable.",
    );
  }
  return response.json() as Promise<T>;
}

async function csrfHeaders(): Promise<Headers> {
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

const identityPath = "/api/v1/identity/";
const workforcePath = "/api/v1/workforce/";
const employeePath = (id: string) => workforcePath + "employees/" + encodeURIComponent(id);
const organizationPath = "/api/v1/organization";
const governancePath = "/api/v1/governance/";
const administratorPath = (id: string) => governancePath + "administrators/" + encodeURIComponent(id);

export const api = {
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
  addLeadNote(id: string, payload: Body<"crmNote">) {
    return mutate<{ data: Data<"crmNote"> }>("/api/v1/crm/leads/" + encodeURIComponent(id) + "/notes", payload);
  },
  async structure() {
    return (await request<{ data: Structure }>(organizationPath)).data;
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
  inviteAdministrator(payload: Body<"inviteSuperAdministrator">) {
    return mutate<{ data: { id: string } }>(governancePath + "administrators", payload);
  },
  resendAdministrator(id: string, reason: string) {
    return mutate<void>(administratorPath(id) + "/resend", { reason });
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
  resendInvitation(id: string) {
    return mutate<void>(employeePath(id) + "/resend");
  },
};
