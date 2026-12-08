import type { components, operations } from "./api-schema";

type ApiErrorPayload = components["schemas"]["ApiError"];
export type EmployeeSession = components["schemas"]["EmployeeSession"];
export type DirectoryPage = components["schemas"]["DirectoryPage"];
export type DirectoryMember = components["schemas"]["DirectoryMember"];
export type Role = components["schemas"]["Role"];
export type EmployeeChanges = components["schemas"]["EmployeeChanges"];
export type ManagedEmployee = components["schemas"]["ManagedEmployee"];
export type WorkforceOptions = components["schemas"]["WorkforceOptions"];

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

export const api = {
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
