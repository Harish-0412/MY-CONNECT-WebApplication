import { expect, test } from "@playwright/test";

test("employee without manual grant sees assigned-lead dialing only", async ({ page }) => {
  await page.context().addCookies([{ name: "my_connect_session", value: "test", domain: "localhost", path: "/" }]);
  await page.route("**/api/v1/**", async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === "/api/v1/me") return route.fulfill({ json: { data: {
      employee_id: "worker", name: "Worker", role: "employee", firebase_uid: null,
      mfa_enrollment_required: false, scope: { organization_id: "org", organization_name: "Workspace",
        branch_id: "branch-1", branch_name: "Main", team_id: "team-1", team_name: "Intake" },
      permissions: ["workspace.read", "directory.read", "crm.read", "telephony.read", "telephony.call"],
    } } });
    if (path === "/api/v1/capabilities") return route.fulfill({ json: { data: { workforce_stream: false, telephony_provider: "fake", telephony_simulation: true } } });
    if (path === "/api/v1/workspace" || path === "/api/v1/telephony/calls" || path === "/api/v1/telephony/tasks" || path === "/api/v1/telephony/dispositions/pending") {
      return route.fulfill({ json: { data: [], meta: { page: 1, per_page: 25, total: 0, active_call_id: null, pending_dispositions: 0 } } });
    }
    if (path === "/api/v1/telephony/admission-context") return route.fulfill({ json: { data: {
      timezone: "Asia/Kolkata", manual_dial_allowed: false, active_call_id: null, pending_dispositions: 0,
      employee_daily_used: 0, employee_daily_limit: 150, account_active_outbound: 0,
      account_outbound_capacity: 8, reserved_inbound_headroom: 2,
    } } });
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto("/#telephony");
  const form = page.getByRole("form", { name: "Place call" });
  await expect(form.getByRole("textbox", { name: "Lead ID" })).toBeVisible();
  await expect(page.getByRole("button", { name: "Phone number", exact: true })).toHaveCount(0);
});
