import { execFileSync } from "node:child_process";
import { createHmac, randomUUID } from "node:crypto";
import path from "node:path";
import { expect, test, type APIRequestContext, type Page } from "@playwright/test";

const mailOrigin = process.env.TIER1_MAIL_URL ?? "http://127.0.0.1:8025";
const originPath = "/api/v1/identity/";
test.use({ actionTimeout: 15_000 });

function artisan(...args: string[]) {
  const nativePhp = process.env.TIER1_ARTISAN_PHP;
  const command = nativePhp ?? "docker";
  const prefix = nativePhp ? ["artisan"] : ["compose", "exec", "-T", "--user", "www-data", "api", "php", "artisan"];
  const cwd = path.resolve(__dirname, nativePhp ? "../../api" : "../..");
  return execFileSync(command, [...prefix, ...args], { cwd, encoding: "utf-8" }).trim();
}

async function mailLink(email: string, route: "activate" | "reset-password") {
  let messageId = "";
  await expect.poll(async () => {
    const messagesResponse = await fetch(mailOrigin + "/api/v1/search?" + new URLSearchParams({ query: "to:" + email }));
    if (!messagesResponse.ok) return false;
    const result = await messagesResponse.json() as { messages?: { ID: string; Subject: string }[] };
    const subject = route === "activate" ? "Activate your workspace account" : "Reset your workspace password";
    messageId = result.messages?.find((item) => item.Subject === subject)?.ID ?? "";
    return Boolean(messageId);
  }, { timeout: 25_000 }).toBe(true);
  const response = await fetch(mailOrigin + "/api/v1/message/" + encodeURIComponent(messageId));
  expect(response.ok).toBe(true);
  const body = await response.json() as { HTML: string };
  const link = body.HTML.match(new RegExp('href="([^"]+/' + route + '#[^"]+)"'))?.[1]?.replaceAll("&amp;", "&");
  if (!link) throw new Error("Account email lacked an activation or reset link.");
  return link;
}

function authenticatorCode(secret: string) {
  const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
  const bits = [...secret].map((letter) => alphabet.indexOf(letter).toString(2).padStart(5, "0")).join("");
  const key = Buffer.from(Array.from({ length: Math.floor(bits.length / 8) }, (_, i) => parseInt(bits.slice(i * 8, i * 8 + 8), 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
  const digest = createHmac("sha1", key).update(counter).digest();
  return ((digest.readUInt32BE(digest.at(-1)! & 15) & 0x7fffffff) % 1_000_000).toString().padStart(6, "0");
}

async function submitPassword(page: Page, link: string, password: string, action: string) {
  await page.goto("about:blank");
  await page.goto(link);
  await page.getByLabel("New password", { exact: true }).fill(password);
  await page.getByLabel("Confirm password", { exact: true }).fill(password);
  await page.getByRole("button", { name: action }).click();
}

async function login(page: Page, email: string, password: string) {
  await page.goto("/");
  await page.getByLabel("Email", { exact: true }).fill(email);
  await page.getByLabel("Password", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
}

async function enroll(page: Page) {
  await expect(page.getByRole("heading", { name: "Secure your account" })).toBeVisible();
  const locked = await page.request.get("/api/v1/workspace", { headers: { Accept: "application/json", Referer: page.url() } });
  expect(locked.status()).toBe(403);
  await page.getByRole("button", { name: "Set up authenticator" }).click();
  const secret = await page.getByTestId("authenticator-secret").innerText();
  await page.getByLabel("Authenticator code").fill(authenticatorCode(secret));
  await page.getByRole("button", { name: "Confirm authenticator" }).click();
  const recoveryCode = await page.getByRole("list", { name: "Recovery codes" }).locator("code").first().innerText();
  await page.getByRole("button", { name: "Continue to workspace" }).click();
  return recoveryCode;
}

async function send(request: APIRequestContext, base: string, url: string, data: unknown, method = "POST") {
  await request.get("/sanctum/csrf-cookie");
  const token = (await request.storageState()).cookies.find((item) => item.name === "XSRF-TOKEN");
  if (!token) throw new Error("Missing CSRF cookie.");
  return request.fetch(url, {
    method, data, headers: { "X-XSRF-TOKEN": decodeURIComponent(token.value), Accept: "application/json", Origin: base },
  });
}

test("T1-01 and T1-04 run through browser sessions, SMTP and the employee lifecycle", async ({ browser, baseURL }) => {
  test.setTimeout(150_000);
  const run = randomUUID().slice(0, 8);
  const name = "Workspace " + run;
  const east = "East " + run;
  const west = "West " + run;
  const firstTeam = "Intake " + run;
  const nextTeam = "Follow-up " + run;
  const admin = "admin-" + run + "@workspace.test";
  const manager = "manager-" + run + "@workspace.test";
  const worker = "employee-" + run + "@workspace.test";
  const replacement = "replacement-" + run + "@workspace.test";
  const password = "Workspace-" + randomUUID();
  const newPassword = "Recovery-" + randomUUID();
  const organization = artisan("workforce:bootstrap", name, "Asia/Kolkata", "Administrator " + run, admin).split(/\r?\n/).at(-1)!;
  const setup = JSON.parse(artisan("workforce:add-team", organization, east, firstTeam));
  const move = JSON.parse(artisan("workforce:add-team", organization, east, nextTeam));
  const other = JSON.parse(artisan("workforce:add-team", organization, west, firstTeam));

  const options = { baseURL, ignoreHTTPSErrors: process.env.PLAYWRIGHT_ALLOW_SELF_SIGNED === "true" };
  const adminContext = await browser.newContext(options);
  const managerContext = await browser.newContext(options);
  const employeeContext = await browser.newContext(options);
  const anonymousContext = await browser.newContext(options);
  try {
    const adminPage = await adminContext.newPage();
    const managerPage = await managerContext.newPage();
    const employeePage = await employeeContext.newPage();
    const activate = await mailLink(admin, "activate");
    await submitPassword(adminPage, activate, password, "Activate account");
    await expect(adminPage.getByRole("status")).toHaveText(/account is activated/);
    await submitPassword(adminPage, activate, password, "Activate account");
    await expect(adminPage.getByRole("main").getByRole("alert")).toHaveText(/already used/);

    await login(adminPage, admin, password);
    const recovery = await enroll(adminPage);
    await expect(adminPage.getByRole("heading", { name: "Organization workspace" })).toBeVisible();
    const sessionCookie = (await adminContext.cookies()).find((cookie) => cookie.name === "my_connect_session");
    expect(sessionCookie?.httpOnly).toBe(true);
    expect(sessionCookie?.sameSite).toBe("Lax");
    expect(sessionCookie?.secure).toBe(baseURL!.startsWith("https://"));

    await adminPage.getByRole("button", { name: "Sign out", exact: true }).click();
    await expect(adminPage.getByRole("heading", { name: "Sign in", exact: true })).toBeVisible();
    await login(adminPage, admin, password);
    await expect(adminPage.getByRole("heading", { name: "Verify your sign-in" })).toBeVisible();
    await adminPage.getByRole("button", { name: "Use a recovery code" }).click();
    await adminPage.getByLabel("Recovery code").fill(recovery);
    await adminPage.getByRole("button", { name: "Verify", exact: true }).click();
    await expect(adminPage.getByRole("heading", { name: "Organization workspace" })).toBeVisible();

    const anonymous = await anonymousContext.newPage();
    await login(anonymous, admin, password);
    await expect(anonymous.getByRole("heading", { name: "Verify your sign-in" })).toBeVisible();
    const used = await send(anonymousContext.request, baseURL!, originPath + "mfa/challenge", { code: recovery, recovery: true });
    expect(used.status()).toBe(422);
    const csrf = await anonymousContext.request.post(originPath + "login", {
      headers: { Origin: baseURL!, Accept: "application/json" }, data: { email: admin, password },
    });
    expect(csrf.status()).toBe(419);

    const inviteManager = await send(adminContext.request, baseURL!, "/api/v1/workforce/employees", {
      name: "Branch manager " + run, email: manager, role: "branch_admin", branch_id: setup.branch_id,
    });
    expect(inviteManager.status()).toBe(201);
    await submitPassword(managerPage, await mailLink(manager, "activate"), password, "Activate account");
    await expect(managerPage.getByRole("status")).toHaveText(/account is activated/);
    await login(managerPage, manager, password);
    await enroll(managerPage);
    await expect(managerPage.getByRole("heading", { name: "Branch workspace" })).toBeVisible();

    const forbidden = await send(managerContext.request, baseURL!, "/api/v1/workforce/employees", {
      name: "Other branch " + run, email: replacement, role: "employee", branch_id: other.branch_id, team_id: other.team_id,
    });
    expect(forbidden.status()).toBe(422);

    const employeeName = "Employee " + run;
    await managerPage.getByRole("button", { name: "Invite employee" }).click();
    await managerPage.getByLabel("Full name").fill(employeeName);
    await managerPage.getByLabel("Employee email").fill(worker);
    await managerPage.getByLabel("Role", { exact: true }).selectOption("employee");
    await managerPage.getByLabel("Branch", { exact: true }).selectOption(setup.branch_id);
    await managerPage.getByLabel("Team", { exact: true }).selectOption(setup.team_id);
    await managerPage.getByLabel("Call endpoint").fill("+12025550154");
    await managerPage.getByRole("button", { name: "Send invitation" }).click();
    await expect(managerPage.getByRole("status")).toHaveText("Invitation queued for delivery.");
    const employeeLink = await mailLink(worker, "activate");
    await submitPassword(employeePage, employeeLink, password, "Activate account");
    await expect(employeePage.getByRole("status")).toHaveText(/account is activated/);
    await login(employeePage, worker, password);
    await expect(employeePage.getByRole("heading", { name: "My workspace" })).toBeVisible();

    const listing = await managerContext.request.get("/api/v1/workforce/employees", { headers: { Referer: managerPage.url(), Accept: "application/json" } });
    const employee = (await listing.json()).data.find((row: { name: string }) => row.name === employeeName);
    expect(employee.extension).toMatch(/^\d+$/);
    const denied = await employeeContext.request.get("/api/v1/workforce/employees/" + employee.id, { headers: { Referer: employeePage.url(), Accept: "application/json" } });
    expect(denied.status()).toBe(403);

    await managerPage.getByRole("button", { name: employeeName }).click();
    await expect(managerPage.getByLabel("Call endpoint")).toHaveValue("+12025550154");
    await managerPage.getByLabel("Team", { exact: true }).selectOption(move.team_id);
    await managerPage.getByLabel("Role", { exact: true }).selectOption("team_leader");
    await managerPage.getByRole("button", { name: "Save changes" }).click();
    await expect(managerPage.getByRole("status")).toHaveText("Employee updated.");
    await expect(managerPage.getByRole("heading", { name: "Membership history" })).toBeVisible();
    expect((await employeeContext.request.get("/api/v1/me", { headers: { Referer: employeePage.url() } })).status()).toBe(401);
    await login(employeePage, worker, password);
    await expect(employeePage.getByRole("heading", { name: "Team workspace" })).toBeVisible();
    await expect(employeePage.getByText(nextTeam, { exact: false }).first()).toBeVisible();
    const stale = await send(managerContext.request, baseURL!, "/api/v1/workforce/employees/" + employee.id, {
      name: employeeName, role: "employee", branch_id: setup.branch_id, team_id: setup.team_id, revision: employee.revision,
    }, "PATCH");
    expect(stale.status()).toBe(409);

    await managerPage.getByRole("button", { name: "Deactivate employee" }).click();
    await managerPage.getByRole("button", { name: "Confirm deactivation" }).click();
    await expect(managerPage.getByRole("status")).toHaveText("Employee deactivated.");
    expect((await employeeContext.request.get("/api/v1/me", { headers: { Referer: employeePage.url() } })).status()).toBe(401);
    const inviteReplacement = await send(managerContext.request, baseURL!, "/api/v1/workforce/employees", {
      name: "Replacement " + run, email: replacement, role: "employee", branch_id: setup.branch_id, team_id: setup.team_id,
    });
    expect(inviteReplacement.status()).toBe(201);
    const replacementId = (await inviteReplacement.json()).data.id;
    const replacementUrl = "/api/v1/workforce/employees/" + replacementId;
    const replacementRecord = await managerContext.request.get(replacementUrl, { headers: { Referer: managerPage.url() } });
    expect((await replacementRecord.json()).data.extension).not.toBe(employee.extension);

    await submitPassword(employeePage, await mailLink(replacement, "activate"), password, "Activate account");
    await expect(employeePage.getByRole("status")).toHaveText(/account is activated/);
    await login(employeePage, replacement, password);
    await expect(employeePage.getByRole("heading", { name: "My workspace" })).toBeVisible();
    const resetPage = await anonymousContext.newPage();
    await resetPage.goto("/forgot-password");
    await resetPage.getByLabel("Email").fill(replacement);
    await resetPage.getByRole("button", { name: "Send reset link" }).click();
    await expect(resetPage.getByRole("status")).toHaveText(/eligible/);
    const resetLink = await mailLink(replacement, "reset-password");
    await submitPassword(resetPage, resetLink, newPassword, "Save password");
    await expect(resetPage.getByRole("status")).toHaveText("Your password has been changed.");
    expect((await employeeContext.request.get("/api/v1/me", { headers: { Referer: employeePage.url() } })).status()).toBe(401);
    await login(employeePage, replacement, newPassword);
    await expect(employeePage.getByRole("heading", { name: "My workspace" })).toBeVisible();
    await submitPassword(resetPage, resetLink, newPassword, "Save password");
    await expect(resetPage.getByRole("main").getByRole("alert")).toHaveText(/already used/);
  } finally {
    await Promise.all([adminContext.close(), managerContext.close(), employeeContext.close(), anonymousContext.close()]);
  }
});
