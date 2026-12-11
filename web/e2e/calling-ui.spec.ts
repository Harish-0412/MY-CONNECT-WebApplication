import { expect, test } from "@playwright/test";

test("calling workspace separates lead and manual dialling", async ({ page }) => {
  await page.context().addCookies([{ name: "my_connect_session", value: "test", domain: "localhost", path: "/" }]);
  await page.route("**/api/v1/**", async (route) => {
    const pathname = new URL(route.request().url()).pathname;
    const data = pathname === "/api/v1/me" ? {
      employee_id: "member-1", firebase_uid: null, mfa_enrollment_required: false,
      name: "Test Member", role: "employee",
      scope: { organization_id: "org-1", organization_name: "Test Workspace", branch_id: "branch-1",
        branch_name: "Main branch", team_id: "team-1", team_name: "Intake" },
      permissions: ["workspace.read", "directory.read", "telephony.read", "telephony.call", "telephony.manual_dial"],
    } : pathname === "/api/v1/capabilities" ? { workforce_stream: false, telephony_provider: "fake", telephony_simulation: true }
      : pathname === "/api/v1/telephony/admission-context" ? {
        timezone: "Asia/Kolkata", manual_dial_allowed: true, active_call_id: null, pending_dispositions: 0,
        employee_daily_used: 2, employee_daily_limit: 150, account_active_outbound: 0,
        account_outbound_capacity: 8, reserved_inbound_headroom: 2,
      } : pathname === "/api/v1/telephony/calls" ? { data: [], meta: {
        page: 1, per_page: 25, total: 0, active_call_id: null, pending_dispositions: 0,
      } } : pathname === "/api/v1/telephony/dispositions/pending" || pathname === "/api/v1/telephony/tasks"
        || pathname === "/api/v1/workspace" ? { data: [], meta: { page: 1, per_page: 25, total: 0 } }
        : pathname === "/api/v1/crm/catalog" ? { version: 1, items: [], stage_targets: [] } : null;
    const direct = ["/api/v1/telephony/calls", "/api/v1/telephony/dispositions/pending",
      "/api/v1/telephony/tasks", "/api/v1/workspace"].includes(pathname);
    if (data === null) await route.fulfill({ status: 404, contentType: "application/json", body: "{}" });
    else await route.fulfill({ contentType: "application/json", body: JSON.stringify(direct ? data : { data }) });
  });

  await page.goto("/#telephony/lead/LEAD-123");
  const form = page.getByRole("form", { name: "Place call" });
  await expect(page.getByRole("button", { name: "Existing lead" })).toHaveAttribute("aria-pressed", "true");
  await expect(form.getByRole("textbox", { name: "Lead ID" })).toHaveValue("LEAD-123");
  await expect(form.getByRole("button", { name: "Place call" })).toBeEnabled();
  await page.getByRole("button", { name: "Phone number", exact: true }).click();
  await expect(form.getByRole("textbox", { name: "Lead ID" })).toHaveCount(0);
  await expect(form.getByRole("button", { name: "Place call" })).toBeDisabled();
  await form.getByRole("textbox", { name: "Phone number" }).fill("+919876543210");
  await expect(form.getByRole("button", { name: "Place call" })).toBeEnabled();
});
