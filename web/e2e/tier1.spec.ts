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

test("T1-02 and T1-03 manage a new organization through its role workspace", async ({ page }) => {
  test.setTimeout(100_000);
  const run = randomUUID().slice(0, 8);
  const email = "structure-" + run + "@workspace.test";
  const password = "Structure-" + randomUUID();
  artisan("workforce:bootstrap", "Structure " + run, "UTC", "Administrator " + run, email);
  await submitPassword(page, await mailLink(email, "activate"), password, "Activate account");
  await expect(page.getByRole("status")).toHaveText(/account is activated/);
  await login(page, email, password);
  await enroll(page);
  await page.getByRole("link", { name: "Organization structure" }).click();
  await page.getByRole("button", { name: "Edit organization" }).click();
  await page.getByLabel("Name", { exact: true }).fill("Service center");
  await page.getByLabel("Business time zone").fill("Asia/Kolkata");
  await page.getByLabel("Reason").fill("Set local business hours");
  await page.getByRole("button", { name: "Save organization" }).click();
  await expect(page.getByText("Business time zone · Asia/Kolkata")).toBeVisible();
  for (const [kind, name] of [["branch", "North"], ["department", "Care"], ["team", "Support"]]) {
    await page.getByRole("button", { name: "Add " + kind, exact: true }).click();
    await page.getByLabel("Name", { exact: true }).fill(name);
    if (kind === "team") await page.getByRole("combobox", { name: "Department", exact: true }).selectOption({ label: "Care" });
    await page.getByLabel("Reason").fill("Open customer service desk");
    await page.getByRole("button", { name: "Save " + kind }).click();
    await expect(page.getByRole("button", { name: "Edit " + name })).toBeVisible();
  }
  await page.getByRole("button", { name: "Edit North" }).click();
  await page.getByLabel("Name", { exact: true }).fill("North service");
  await page.getByLabel("Reason").fill("Update branch name");
  const branchUpdate = page.waitForResponse((response) => response.url().includes("/organization/branches/") && response.request().method() === "PATCH");
  await page.getByRole("button", { name: "Save branch" }).click();
  expect((await branchUpdate).status()).toBe(204);
  await expect(page.getByRole("button", { name: "Edit North service" })).toBeVisible();
  await page.getByRole("button", { name: "Remove Care" }).click();
  await page.getByLabel("Reason").fill("Close department");
  await page.getByRole("button", { name: "Confirm removal" }).click();
  await expect(page.getByRole("main").getByRole("alert")).toContainText("linked records");
  await page.getByRole("button", { name: "Cancel" }).click();
  await page.getByRole("link", { name: "Employee management" }).click();
  await page.getByRole("button", { name: "Invite employee" }).click();
  await page.getByLabel("Role", { exact: true }).selectOption("employee");
  await page.getByLabel("Branch", { exact: true }).selectOption({ label: "North service" });
  await page.getByLabel("Team", { exact: true }).selectOption({ label: "Support" });
  await page.getByRole("link", { name: "Organization structure" }).click();
  for (const name of ["Support", "Care", "North service"]) {
    await page.getByRole("button", { name: "Remove " + name }).click();
    await page.getByLabel("Reason").fill("Close unused desk");
    await page.getByRole("button", { name: "Confirm removal" }).click();
    await expect(page.getByRole("button", { name: "Remove " + name })).toHaveCount(0);
  }
  await page.getByRole("link", { name: "Privileged audit" }).click();
  await expect(page.getByText("branches.deleted")).toBeVisible();
});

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
    await managerPage.getByRole("link", { name: "Organization structure" }).click();
    await expect(managerPage.getByRole("button", { name: "Add department" })).toBeVisible();
    await expect(managerPage.getByRole("button", { name: "Add branch" })).toHaveCount(0);
    await expect(managerPage.getByText(west, { exact: true })).toHaveCount(0);
    const outside = await managerContext.request.get("/api/v1/organization/branches/" + other.branch_id, { headers: { Referer: managerPage.url() } });
    expect(outside.status()).toBe(404);
    await expect(managerPage.getByRole("link", { name: "Administrators", exact: true })).toHaveCount(0);
    await managerPage.getByRole("link", { name: "Employee management" }).click();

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
    await expect(employeePage.getByRole("link", { name: "Organization structure" })).toHaveCount(0);

    const listing = await managerContext.request.get("/api/v1/workforce/employees", { headers: { Referer: managerPage.url(), Accept: "application/json" } });
    const employee = (await listing.json()).data.find((row: { name: string }) => row.name === employeeName);
    expect(employee.extension).toMatch(/^\d+$/);
    const denied = await employeeContext.request.get("/api/v1/workforce/employees/" + employee.id, { headers: { Referer: employeePage.url(), Accept: "application/json" } });
    expect(denied.status()).toBe(403);

    await test.step("Open a branch enquiry and read its lead timeline as the assigned employee", async () => {
      const settings = "/api/v1/crm/catalog-settings";
      const openStage = await send(adminContext.request, baseURL!, settings, {
        kind: "stage", label: "Open enquiry", options: { initial: true, next: [] },
      });
      expect(openStage.status()).toBe(201);
      const openId = (await openStage.json()).data.id;
      const qualified = await send(adminContext.request, baseURL!, settings, {
        kind: "stage", label: "Qualified", options: { initial: false, next: [] },
      });
      expect(qualified.status()).toBe(201);
      const updated = await send(adminContext.request, baseURL!, settings + "/" + openId, {
        label: "Open enquiry", revision: 1, archived: false, options: { initial: true, next: [(await qualified.json()).data.id] },
      }, "PATCH");
      expect(updated.status()).toBe(200);

      await managerPage.getByRole("link", { name: "CRM settings" }).click();
      await managerPage.getByRole("combobox", { name: "Catalog" }).selectOption("source");
      await managerPage.getByRole("button", { name: "Add entry" }).click();
      await managerPage.getByLabel("Label", { exact: true }).fill("Branch event");
      await managerPage.getByRole("button", { name: "Save entry" }).click();
      await expect(managerPage.getByRole("button", { name: "Edit Branch event" })).toBeVisible();

      await managerPage.getByRole("link", { name: "Customer directory" }).click();
      await managerPage.getByRole("link", { name: "New customer enquiry" }).click();
      await managerPage.getByLabel("Contact name").fill("Customer " + run);
      await managerPage.getByLabel("Phone country (two-letter code)").fill("US");
      await managerPage.getByLabel("Contact phone").fill("(202) 555-0123");
      await managerPage.getByLabel("Enquiry title").fill("Service visit " + run);
      await managerPage.getByRole("combobox", { name: "Initial owner" }).selectOption({ label: employeeName });
      await managerPage.getByRole("combobox", { name: "Lead source" }).selectOption({ label: "Branch event (Branch)" });
      await managerPage.getByRole("button", { name: "Open enquiry" }).click();
      await expect(managerPage.getByRole("heading", { name: "Service visit " + run })).toBeVisible();
      await managerPage.getByRole("combobox", { name: "Move to stage" }).selectOption({ label: "Qualified (Organization)" });
      await managerPage.getByRole("button", { name: "Save lead update" }).click();
      await expect(managerPage.getByText("Lead updated", { exact: true })).toBeVisible();
      await managerPage.getByLabel("Timeline note").fill("Confirmed the visit");
      await managerPage.getByRole("button", { name: "Save note" }).click();
      await expect(managerPage.getByText("Confirmed the visit")).toBeVisible();
      await employeePage.getByRole("link", { name: "Customer directory" }).click();
      await employeePage.getByRole("link", { name: "Customer " + run }).click();
      await employeePage.getByRole("link", { name: "Service visit " + run }).click();
      await expect(employeePage.getByText("Confirmed the visit")).toBeVisible();
      await expect(employeePage.getByText("Branch event", { exact: true })).toBeVisible();
      await expect(employeePage.getByRole("button", { name: "Save note" })).toHaveCount(0);
      await managerPage.getByRole("link", { name: "Employee management" }).click();
    });

    await test.step("Queue a private import, review rejected rows and replay the commit", async () => {
      const request = managerContext.request;
      await request.get("/sanctum/csrf-cookie");
      const csrf = (await request.storageState()).cookies.find((cookie) => cookie.name === "XSRF-TOKEN")!;
      const response = await request.post("/api/v1/crm/imports", {
        headers: { Origin: baseURL!, Accept: "application/json", "X-XSRF-TOKEN": decodeURIComponent(csrf.value) },
        multipart: {
          branch_id: setup.branch_id, request_id: randomUUID(),
          file: { name: "enquiries.csv", mimeType: "text/csv", buffer: Buffer.from(
            "title,name,phone,country\nImported enquiry,Queued contact,2025550142,US\nInvalid,Missing phone,,US\n",
          ) },
        },
      });
      expect(response.status()).toBe(201);
      const path = "/api/v1/crm/imports/" + (await response.json()).data.id;
      const get = () => request.get(path, { headers: { Referer: managerPage.url(), Accept: "application/json" } });
      await expect.poll(async () => (await (await get()).json()).data.status, { timeout: 25_000 }).toBe("ready");
      const preview = (await (await get()).json()).data;
      expect(preview.rows.map((row: { status: string }) => row.status)).toEqual(["ready", "invalid"]);
      const payload = { revision: preview.revision };
      const first = await send(request, baseURL!, path + "/commit", payload);
      expect(first.status()).toBe(200);
      const result = (await first.json()).data;
      expect(result).toMatchObject({ created: 1, invalid: 1 });
      const retry = await send(request, baseURL!, path + "/commit", payload);
      expect((await retry.json()).data).toEqual(result);
    });

    await managerPage.getByRole("button", { name: employeeName }).click();
    await expect(managerPage.getByLabel("Call endpoint")).toHaveValue("+12025550154");
    // A simultaneous name edit leaves the current editor on its original revision.
    const currentName = employeeName + " updated";
    const changedName = await send(adminContext.request, baseURL!, "/api/v1/workforce/employees/" + employee.id, {
      revision: employee.revision, name: currentName, role: "employee", branch_id: setup.branch_id,
      team_id: setup.team_id, endpoint: "+12025550154",
    }, "PATCH");
    expect(changedName.status()).toBe(204);
    const staleSave = managerPage.waitForResponse((response) =>
      response.url().endsWith("/workforce/employees/" + employee.id) && response.request().method() === "PATCH");
    await managerPage.getByRole("button", { name: "Save changes" }).click();
    expect((await staleSave).status()).toBe(409);
    await expect(managerPage.getByRole("main").getByRole("alert")).toContainText("Review the current record");
    await expect(managerPage.getByLabel("Full name")).toHaveValue(currentName);
    await managerPage.getByLabel("Team", { exact: true }).selectOption(move.team_id);
    await managerPage.getByLabel("Role", { exact: true }).selectOption("team_leader");
    await managerPage.getByLabel("Reason for access or endpoint change").fill("Assigned as follow-up team lead");
    await managerPage.getByRole("button", { name: "Save changes" }).click();
    await expect(managerPage.getByRole("status")).toHaveText("Employee updated.");
    await expect(managerPage.getByRole("heading", { name: "Membership history" })).toBeVisible();
    expect((await employeeContext.request.get("/api/v1/me", { headers: { Referer: employeePage.url() } })).status()).toBe(401);
    await login(employeePage, worker, password);
    await expect(employeePage.getByRole("heading", { name: "Team workspace" })).toBeVisible();
    await employeePage.getByRole("link", { name: "Organization structure" }).click();
    await expect(employeePage.getByRole("region", { name: "teams", exact: true })).toContainText(nextTeam);
    await expect(employeePage.getByRole("button", { name: "Add team" })).toHaveCount(0);
    await expect(employeePage.getByText(nextTeam, { exact: false }).first()).toBeVisible();
    const stale = await send(managerContext.request, baseURL!, "/api/v1/workforce/employees/" + employee.id, {
      name: employeeName, role: "employee", branch_id: setup.branch_id, team_id: setup.team_id, revision: employee.revision,
    }, "PATCH");
    expect(stale.status()).toBe(409);

    await managerPage.getByRole("button", { name: "Deactivate employee" }).click();
    await managerPage.getByLabel("Deactivation reason").fill("Temporary assignment completed");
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

type StreamFrame = { name: string; cursor: string; payload: { type?: string; employee_id?: string } };

async function observeWorkforce(context: import("@playwright/test").BrowserContext) {
  await context.addInitScript(() => {
    const Base = window.EventSource;
    const frames: StreamFrame[] = [];
    Object.assign(window, { workforceTestFrames: frames });
    window.EventSource = class extends Base {
      constructor(url: string | URL, init?: EventSourceInit) {
        super(url, init);
        if (!String(url).includes("/api/v1/workforce/events")) return;
        for (const name of ["ready", "workforce-change", "access-revoked"]) {
          this.addEventListener(name, (event) => {
            const frame = event as MessageEvent<string>;
            frames.push({ name, cursor: frame.lastEventId, payload: JSON.parse(frame.data) });
          });
        }
      }
    };
  });
}

function streamFrames(page: Page) {
  return page.evaluate(() => (window as Window & { workforceTestFrames?: StreamFrame[] }).workforceTestFrames ?? []);
}

async function expectFrame(page: Page, name: string, type?: string, employee?: string) {
  await expect.poll(async () => (await streamFrames(page)).some((frame) =>
    frame.name === name && (type === undefined || (frame.payload.type === type && frame.payload.employee_id === employee)),
  ), { timeout: 8_000 }).toBe(true);
}

test("T1-05 and T1-06 revoke open streams and preserve an MFA-ready Super Admin under concurrent changes", async ({ browser, baseURL }) => {
  test.setTimeout(150_000);
  const base = baseURL!;
  const run = randomUUID().slice(0, 8);
  const primaryEmail = "primary-" + run + "@workspace.test";
  const backupEmail = "backup-" + run + "@workspace.test";
  const workerEmail = "worker-" + run + "@workspace.test";
  const observerEmail = "observer-" + run + "@workspace.test";
  const password = "Governance-" + randomUUID();
  const organization = artisan("workforce:bootstrap", "Governance " + run, "Asia/Kolkata", "Primary " + run, primaryEmail).split(/\r?\n/).at(-1)!;
  const original = JSON.parse(artisan("workforce:add-team", organization, "First branch", "First team"));
  const moved = JSON.parse(artisan("workforce:add-team", organization, "First branch", "Second team"));
  const unrelated = JSON.parse(artisan("workforce:add-team", organization, "Other branch", "Other team"));
  const options = { baseURL, ignoreHTTPSErrors: process.env.PLAYWRIGHT_ALLOW_SELF_SIGNED === "true" };
  const primary = await browser.newContext(options);
  const backup = await browser.newContext(options);
  const worker = await browser.newContext(options);
  const observer = await browser.newContext(options);
  const governance = "/api/v1/governance/";
  const workforce = "/api/v1/workforce/";
  const requestHeaders = { Referer: base + "/", Accept: "application/json" };
  try {
    await Promise.all([primary, backup, worker, observer].map(observeWorkforce));
    const primaryPage = await primary.newPage();
    const backupPage = await backup.newPage();
    const workerPage = await worker.newPage();
    const observerPage = await observer.newPage();
    await submitPassword(primaryPage, await mailLink(primaryEmail, "activate"), password, "Activate account");
    await expect(primaryPage.getByRole("status")).toHaveText(/account is activated/);
    await login(primaryPage, primaryEmail, password);
    const primaryRecovery = await enroll(primaryPage);
    await expectFrame(primaryPage, "ready");
    await primaryPage.getByRole("button", { name: "Sign out", exact: true }).click();
    await expect(primaryPage.getByRole("heading", { name: "Sign in", exact: true })).toBeVisible();
    await login(primaryPage, primaryEmail, password);
    await primaryPage.getByRole("button", { name: "Use a recovery code" }).click();
    await primaryPage.getByLabel("Recovery code").fill(primaryRecovery);
    await primaryPage.getByRole("button", { name: "Verify", exact: true }).click();
    await expect(primaryPage.getByRole("heading", { name: "Organization workspace" })).toBeVisible();

    const previous = await primary.request.get(governance + "administrators", { headers: requestHeaders });
    expect(previous.ok()).toBe(true);
    const first = (await previous.json()).data[0];
    const rejectedWithoutReason = await send(primary.request, base, governance + "administrators", {
      name: "Backup " + run, email: backupEmail,
    });
    expect(rejectedWithoutReason.status()).toBe(422);
    await primaryPage.getByRole("link", { name: "Administrators", exact: true }).click();
    await primaryPage.getByRole("button", { name: "Invite administrator" }).click();
    await primaryPage.getByLabel("Administrator name").fill("Backup " + run);
    await primaryPage.getByLabel("Administrator email").fill(backupEmail);
    await primaryPage.getByLabel("Reason", { exact: true }).fill("Provide an independent administrator recovery path");
    const submitted = primaryPage.waitForResponse((response) => response.url().endsWith(governance + "administrators") && response.request().method() === "POST");
    await primaryPage.getByRole("button", { name: "Send administrator invitation" }).click();
    const invite = await submitted;
    expect(invite.status()).toBe(201);
    const secondId = (await invite.json()).data.id;
    expect(secondId).not.toBe(first.id);
    await primaryPage.getByRole("row", { name: "Primary " + run }).getByRole("button", { name: "Deactivate" }).click();
    await primaryPage.getByLabel("Reason", { exact: true }).fill("Retirement requested");
    await primaryPage.getByRole("button", { name: "Confirm deactivation" }).click();
    await expect(primaryPage.getByRole("main").getByRole("alert")).toContainText("Keep at least one active Super Admin");
    const cannotDeactivate = await send(primary.request, base, governance + "administrators/" + first.id + "/deactivate", {
      revision: first.revision, reason: "Verify the last administrator remains available",
    });
    expect(cannotDeactivate.status()).toBe(409);
    expect((await cannotDeactivate.json()).error.code).toBe("LAST_ACTIVE_SUPER_ADMIN");

    await submitPassword(backupPage, await mailLink(backupEmail, "activate"), password, "Activate account");
    await expect(backupPage.getByRole("status")).toHaveText(/account is activated/);
    await login(backupPage, backupEmail, password);
    const recovery = await enroll(backupPage);
    await expectFrame(backupPage, "ready");
    await backupPage.getByRole("button", { name: "Sign out", exact: true }).click();
    await expect(backupPage.getByRole("heading", { name: "Sign in", exact: true })).toBeVisible();
    await login(backupPage, backupEmail, password);
    await expect(backupPage.getByRole("heading", { name: "Verify your sign-in" })).toBeVisible();
    const accepted = await send(backup.request, base, originPath + "mfa/challenge", { code: recovery, recovery: true });
    expect(accepted.status()).toBe(200);
    await backupPage.reload();
    await expectFrame(backupPage, "ready");
    const both = await primary.request.get(governance + "administrators", { headers: requestHeaders });
    expect((await both.json()).data.map((admin: { status: string }) => admin.status)).toEqual(["ready", "ready"]);
    await primaryPage.getByRole("button", { name: "Refresh enrollment states" }).click();
    await expect(primaryPage.getByRole("row", { name: "Backup " + run })).toContainText("MFA ready");
    await primaryPage.getByRole("link", { name: "Privileged audit" }).click();
    await expect(primaryPage.getByText("Provide an independent administrator recovery path")).toBeVisible();

    const inviteWorker = await send(primary.request, base, workforce + "employees", {
      name: "Worker " + run, email: workerEmail, role: "employee", branch_id: original.branch_id, team_id: original.team_id,
    });
    expect(inviteWorker.status()).toBe(201);
    const workerId = (await inviteWorker.json()).data.id;
    const inviteObserver = await send(primary.request, base, workforce + "employees", {
      name: "Observer " + run, email: observerEmail, role: "team_leader", branch_id: unrelated.branch_id, team_id: unrelated.team_id,
    });
    expect(inviteObserver.status()).toBe(201);
    const observerId = (await inviteObserver.json()).data.id;
    await submitPassword(workerPage, await mailLink(workerEmail, "activate"), password, "Activate account");
    await expect(workerPage.getByRole("status")).toHaveText(/account is activated/);
    await login(workerPage, workerEmail, password);
    await expectFrame(workerPage, "ready");
    await submitPassword(observerPage, await mailLink(observerEmail, "activate"), password, "Activate account");
    await expect(observerPage.getByRole("status")).toHaveText(/account is activated/);
    await login(observerPage, observerEmail, password);
    await expectFrame(observerPage, "ready");
    expect((await observer.request.get(governance + "audit", { headers: requestHeaders })).status()).toBe(403);

    const originalRecord = await primary.request.get(workforce + "employees/" + workerId, { headers: requestHeaders });
    const originalRevision = (await originalRecord.json()).data.revision;
    const move = await send(primary.request, base, workforce + "employees/" + workerId, {
      name: "Worker " + run, role: "employee", branch_id: moved.branch_id, team_id: moved.team_id,
      revision: originalRevision, reason: "Move to the second team",
    }, "PATCH");
    expect(move.status()).toBe(204);
    await expectFrame(workerPage, "access-revoked");
    await expectFrame(primaryPage, "workforce-change", "employee.scope_changed", workerId);
    const resumeFrom = (await streamFrames(primaryPage)).find(({ payload }) =>
      payload.type === "employee.scope_changed" && payload.employee_id === workerId)!.cursor;
    await expect(workerPage.getByRole("heading", { name: "Sign in", exact: true })).toBeVisible();
    expect((await worker.request.get("/api/v1/me", { headers: requestHeaders })).status()).toBe(401);
    await login(workerPage, workerEmail, password);
    await expectFrame(workerPage, "ready");
    expect((await worker.request.get("/api/v1/me", { headers: requestHeaders })).ok()).toBe(true);

    const retire = await send(primary.request, base, workforce + "employees/" + workerId + "/deactivate", {
      revision: originalRevision + 1, reason: "End the employee placement",
    });
    expect(retire.status()).toBe(204);
    await expectFrame(workerPage, "access-revoked");
    await expectFrame(primaryPage, "workforce-change", "employee.offboarded", workerId);
    expect((await worker.request.get("/api/v1/me", { headers: requestHeaders })).status()).toBe(401);
    expect((await primary.request.get("/api/v1/me", { headers: requestHeaders })).ok()).toBe(true);
    const replayed = await primaryPage.evaluate(async ({ cursor, employee }) => {
      const abort = new AbortController();
      const timeout = window.setTimeout(() => abort.abort(), 8000);
      try {
        const response = await fetch("/api/v1/workforce/events", {
          headers: { "Last-Event-ID": cursor }, signal: abort.signal,
        });
        const reader = response.body?.getReader();
        if (!response.ok || !reader) return false;
        const decoder = new TextDecoder();
        let data = "";
        for (;;) {
          const chunk = await reader.read();
          if (chunk.done) return false;
          data += decoder.decode(chunk.value, { stream: true });
          if (data.includes('"type":"employee.offboarded","employee_id":"' + employee + '"')) return true;
        }
      } finally {
        clearTimeout(timeout);
        abort.abort();
      }
    }, { cursor: resumeFrom, employee: workerId });
    expect(replayed).toBe(true);
    const observerRecord = await primary.request.get(workforce + "employees/" + observerId, { headers: requestHeaders });
    const observerRevision = (await observerRecord.json()).data.revision;
    const observerMove = await send(primary.request, base, workforce + "employees/" + observerId, {
      name: "Observer " + run, role: "employee", branch_id: unrelated.branch_id, team_id: unrelated.team_id,
      revision: observerRevision, reason: "Change role in the other branch",
    }, "PATCH");
    expect(observerMove.status()).toBe(204);
    await expectFrame(primaryPage, "workforce-change", "employee.scope_changed", observerId);
    expect((await streamFrames(workerPage)).filter(({ name }) => name === "workforce-change")).toHaveLength(0);
    expect((await streamFrames(observerPage)).some(({ payload }) => payload.employee_id === workerId)).toBe(false);

    const audit = await primary.request.get(governance + "audit", { headers: requestHeaders });
    const records = (await audit.json()).data;
    expect(records).toEqual(expect.arrayContaining([
      expect.objectContaining({
        actor_employee_id: first.id, action: "employee.deactivated", target_employee_id: workerId,
        reason: "End the employee placement", occurred_at: expect.stringMatching(/Z$/),
        scope: { organization_id: organization, branch_id: moved.branch_id, team_id: moved.team_id },
      }),
      expect.objectContaining({ action: "administrator.mfa_recovery_used", actor_employee_id: secondId }),
    ]));
    expect(JSON.stringify(records).includes(recovery)).toBe(false);

    const contenders = [
      { context: primary, self: first.id, target: secondId },
      { context: backup, self: secondId, target: first.id },
    ];
    const outcomes = await Promise.all(contenders.map(({ context, target }) =>
      send(context.request, base, governance + "administrators/" + target + "/deactivate", {
        revision: 1, reason: "Concurrent administrator retirement check",
      }),
    ));
    expect(outcomes.filter((response) => response.status() === 204)).toHaveLength(1);
    expect(outcomes.filter((response) => response.status() !== 204).every((response) => [401, 403, 409].includes(response.status()))).toBe(true);
    const survivor = contenders[outcomes.findIndex((response) => response.status() === 204)];
    const finalAdmin = survivor.self;
    const final = await survivor.context.request.get(governance + "administrators", { headers: requestHeaders });
    expect(final.ok()).toBe(true);
    expect((await final.json()).data.filter((admin: { status: string }) => admin.status === "ready")).toEqual([
      expect.objectContaining({ id: finalAdmin }),
    ]);
  } finally {
    await Promise.all([primary.close(), backup.close(), worker.close(), observer.close()]);
  }
});
