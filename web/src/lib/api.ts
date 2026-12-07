import type { components, operations } from "./api-schema";

type ApiErrorPayload = components["schemas"]["ApiError"];
export type EmployeeSession = components["schemas"]["EmployeeSession"];
export type DirectoryPage = components["schemas"]["DirectoryPage"];
export type DirectoryMember = components["schemas"]["DirectoryMember"];
export type Role = components["schemas"]["Role"];

type OpenSession = operations["openDemoSession"]["requestBody"]["content"]["application/json"];
type Capabilities = operations["capabilities"]["responses"][200]["content"]["application/json"];
type CurrentEmployee = operations["currentEmployee"]["responses"][200]["content"]["application/json"];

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
  if (response.status === 204) return undefined as T;
  if (!response.ok) {
    const body = await response.json().catch(() => null) as { error?: ApiErrorPayload } | null;
    throw new ApiError(
      response.status,
      body?.error?.code ?? "INTERNAL_ERROR",
      body?.error?.message ?? "The workspace service is unavailable.",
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
    await request<void>("/api/v1/session", { method: "DELETE", headers: await csrfHeaders() });
  },
};
