import { expect, test } from "@playwright/test";

const base = ["workspace.read", "directory.read", "crm.read", "notification.read", "schedule.read", "telephony.read", "telephony.call"];
const permissions = {
  employee: base,
  team_leader: [...base, "structure.read", "crm.assign", "schedule.manage", "telephony.dispositions.resolve", "telephony.tasks.manage"],
  branch_admin: [...base, "structure.read", "teams.manage", "workforce.manage", "crm.intake", "crm.import", "crm.assign", "privacy.read", "privacy.manage", "notification.manage", "schedule.manage", "workflow.override", "telephony.dispositions.resolve", "telephony.tasks.manage"],
  super_admin: [...base, "structure.read", "organization.manage", "branches.manage", "teams.manage", "workforce.manage", "governance.manage", "governance.audit.read", "crm.intake", "crm.import", "crm.assign", "privacy.read", "privacy.manage", "notification.manage", "schedule.manage", "workflow.override", "telephony.dispositions.resolve", "telephony.tasks.manage"],
} as const;

const expected = {
  employee: ["welcome", "navigation", "hero", "metrics", "callbacks", "enquiries", "outcomes", "account", "directory", "calling", "place-call", "live-call", "call-tasks", "dispositions", "call-history", "customers", "communications", "inbox", "work-queue", "schedules"],
  team_leader: ["welcome", "navigation", "hero", "metrics", "callbacks", "enquiries", "outcomes", "account", "structure", "directory", "calling", "place-call", "live-call", "call-tasks", "dispositions", "call-history", "customers", "assignments", "communications", "inbox", "work-queue", "schedules"],
  branch_admin: ["welcome", "navigation", "hero", "metrics", "callbacks", "enquiries", "outcomes", "account", "structure", "directory", "workforce", "calling", "place-call", "live-call", "call-tasks", "dispositions", "call-history", "customers", "imports", "assignments", "privacy", "catalog", "communications", "inbox", "work-queue", "schedules", "delivery"],
  super_admin: ["welcome", "navigation", "hero", "metrics", "callbacks", "enquiries", "outcomes", "analytics", "account", "structure", "directory", "workforce", "bulk-setup", "calling", "place-call", "live-call", "call-tasks", "dispositions", "call-history", "central-telephony", "provider-inbox", "customers", "imports", "assignments", "privacy", "catalog", "communications", "inbox", "work-queue", "schedules", "delivery", "administrators", "audit", "readiness"],
} as const;

const targets: Record<string, string> = {
  welcome: '[data-tour="page-heading"]', navigation: '[data-tour="dashboard-nav"]',
  hero: '[data-tour="work-hero"]', metrics: '[data-tour="work-metrics"]',
  callbacks: '[data-tour="work-tasks"]', enquiries: '[data-tour="work-leads"]',
  outcomes: '[data-tour="work-outcomes"]', analytics: '[data-tour="dashboard-toolbar"]',
  account: '[data-tour="account-tools"]', structure: "#organization", directory: "#directory",
  workforce: "#workforce", "bulk-setup": "#bulk-setup", calling: "#telephony-title", "place-call": "#start-call-title", "live-call": '[aria-label="Live call monitor"]',
  "call-tasks": "#tasks-queue-title", dispositions: "#dispositions-queue-title",
  "call-history": "#recent-calls-title", customers: "#customers-title", imports: "#imports-title",
  "central-telephony": "#central-settings-title", "provider-inbox": "#inbox-title",
  assignments: "#assignments-title", privacy: "#privacy-title", catalog: "#catalog-title",
  communications: '[data-tour="communications-tabs"]', inbox: '[data-tour="communications-content"]',
  "work-queue": '[data-tour="communications-content"]', schedules: '[data-tour="communications-content"]',
  delivery: '[data-tour="communications-content"]', administrators: "#administrators-title",
  audit: "#audit-title", readiness: "#readiness-title",
};

const dashboard = {
  timezone: "Asia/Kolkata",
  people: { total: 1, active: 1, invited: 0, offboarded: 0, roles: [{ role: "employee", total: 1 }] },
  structure: { branches: 1, departments: 1, teams: 1 },
  enquiries: { total: 0, contacts: 0, activity: Array.from({ length: 14 }, (_, index) => ({ date: new Date(Date.now() - (13 - index) * 86400000).toISOString().slice(0, 10), count: 0 })), recent: [] },
  operations: { leads_in_scope: 0, unassigned_leads: 0, tasks_due_today: 0, overdue_tasks: 0, active_calls: 0, pending_dispositions: 0, leads: [], tasks: [], recent_calls: [] },
};

for (const role of ["employee", "team_leader", "branch_admin", "super_admin"] as const) {
  test(`${role} first login tour covers accessible pages and can be replayed`, async ({ page }) => {
    test.setTimeout(60000);
    await page.context().addCookies([{ name: "my_connect_session", value: "test", domain: "localhost", path: "/" }]);
    await page.route("**/api/v1/**", async (route) => {
      const path = new URL(route.request().url()).pathname;
      if (path === "/api/v1/me") return route.fulfill({ json: { data: {
        employee_id: `tour-${role}`, name: "Tour User", role, firebase_uid: `uid-${role}`,
        mfa_enrollment_required: false,
        scope: { organization_id: "org", organization_name: "Workspace", branch_id: role === "super_admin" ? null : "branch-1", branch_name: role === "super_admin" ? null : "Main", team_id: role === "employee" || role === "team_leader" ? "team-1" : null, team_name: role === "employee" || role === "team_leader" ? "Intake" : null },
        permissions: permissions[role],
      } } });
      if (path === "/api/v1/dashboard") return route.fulfill({ json: { data: { ...dashboard, structure: role === "employee" ? null : dashboard.structure } } });
      if (path === "/api/v1/workspace") return route.fulfill({ json: { data: [], meta: { page: 1, per_page: 25, total: 0 } } });
      if (path === "/api/v1/capabilities") return route.fulfill({ json: { data: { workforce_stream: false, telephony_provider: "fake", telephony_simulation: false } } });
      return route.fulfill({ status: 404, json: {} });
    });

    const home = role === "employee" ? "my-work" : role.replace("_", "-");
    await page.goto(`/#workspace/${home}`);
    const dialog = page.getByRole("dialog", { name: /Welcome to your .* workspace/ });
    await expect(dialog).toBeVisible();
    for (const [index, id] of expected[role].entries()) {
      await expect(page.locator('[role="dialog"][data-tour-step]')).toHaveAttribute("data-tour-step", id);
      await expect(page.locator(targets[id])).toBeVisible();
      if (id === "directory") await expect(page).toHaveURL(/\/organization#directory$/);
      if (id === "directory" && role === "employee") {
        await page.reload();
        await expect(page.locator('[role="dialog"][data-tour-step]')).toHaveAttribute("data-tour-step", "directory");
      }
      if (id === "assignments") await expect(page).toHaveURL(/#assignments$/);
      if (id === "privacy") await expect(page).toHaveURL(/#privacy$/);
      if (index < expected[role].length - 1) await page.locator('[role="dialog"][data-tour-step]').getByRole("button", { name: /^Next/ }).click();
    }
    await page.getByRole("button", { name: "Finish tour" }).click();
    await expect(page.getByRole("dialog")).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`#workspace/${home}$`));
    await page.reload();
    await expect(page.getByRole("dialog")).toHaveCount(0);
    await page.getByRole("button", { name: "Take a workspace tour" }).click();
    await expect(page.locator('[role="dialog"][data-tour-step]')).toHaveAttribute("data-tour-step", "welcome");
  });
}

test("first-login tour fits a small screen and respects reduced motion", async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.emulateMedia({ reducedMotion: "reduce" });
  await page.context().addCookies([{ name: "my_connect_session", value: "test", domain: "localhost", path: "/" }]);
  await page.route("**/api/v1/**", async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === "/api/v1/me") return route.fulfill({ json: { data: {
      employee_id: "tour-mobile", name: "Mobile Worker", role: "employee", firebase_uid: "uid-mobile", mfa_enrollment_required: false,
      scope: { organization_id: "org", organization_name: "Workspace", branch_id: "branch-1", branch_name: "Main", team_id: "team-1", team_name: "Intake" },
      permissions: permissions.employee,
    } } });
    if (path === "/api/v1/dashboard") return route.fulfill({ json: { data: { ...dashboard, structure: null } } });
    if (path === "/api/v1/workspace") return route.fulfill({ json: { data: [], meta: { page: 1, per_page: 25, total: 0 } } });
    if (path === "/api/v1/capabilities") return route.fulfill({ json: { data: { workforce_stream: false } } });
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto("/#workspace/my-work");
  const dialog = page.locator('[role="dialog"][data-tour-step="welcome"]');
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole("button", { name: "Next" })).toBeVisible();
  const rect = await dialog.boundingBox();
  expect(rect).not.toBeNull();
  expect(rect!.x).toBeGreaterThanOrEqual(0);
  expect(rect!.x + rect!.width).toBeLessThanOrEqual(390);
  expect(rect!.y + rect!.height).toBeLessThanOrEqual(844);
  await page.screenshot({ path: test.info().outputPath("tour-mobile.png") });
  await dialog.getByRole("button", { name: "Next" }).click();
  await expect(page.locator('[role="dialog"][data-tour-step="navigation"]')).toBeVisible();
  await page.keyboard.press("Escape");
  await expect(page.getByRole("dialog")).toHaveCount(0);
});
