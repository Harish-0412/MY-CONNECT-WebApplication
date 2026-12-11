import { expect, test } from "@playwright/test";

test("team leader assignment UI keeps owners and round robin in the team", async ({ page }) => {
  await page.context().addCookies([{ name: "my_connect_session", value: "test", domain: "localhost", path: "/" }]);
  let submittedTeam = "";
  await page.route("**/api/v1/**", async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname;
    if (path === "/api/v1/me") return route.fulfill({ json: { data: {
      employee_id: "leader", name: "Team Leader", role: "team_leader", firebase_uid: null,
      mfa_enrollment_required: false, scope: { organization_id: "org", organization_name: "Workspace",
        branch_id: "branch-1", branch_name: "Main", team_id: "team-1", team_name: "Intake" },
      permissions: ["workspace.read", "directory.read", "crm.read", "crm.assign"],
    } } });
    if (path === "/api/v1/workspace") return route.fulfill({ json: { data: [], meta: { page: 1, per_page: 25, total: 0 } } });
    if (path === "/api/v1/crm/queues") return route.fulfill({ json: { data: [{ id: "01TEAMLEADTEST0000000000001", title: "Call customer", contact_name: "Asha", branch: "Main", branch_id: "branch-1", version: 1, created_at: new Date().toISOString() }], meta: { page: 1, per_page: 50, total: 1 } } });
    if (path === "/api/v1/crm/assignment-owners") {
      expect(url.searchParams.get("team_id")).toBe("team-1");
      return route.fulfill({ json: { data: [{ id: "worker-1", name: "Team member", team_id: "team-1" }] } });
    }
    if (path === "/api/v1/crm/assignments/round-robin") {
      submittedTeam = (route.request().postDataJSON() as { team_id: string }).team_id;
      return route.fulfill({ json: { data: { assigned: 1, distribution: [{ employee_id: "worker-1", count: 1 }] } } });
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto("/#assignments");
  await expect(page.getByRole("heading", { name: "Assignment queue" })).toBeVisible();
  const owner = page.getByLabel("Assign to");
  await expect(owner.locator("option")).toHaveCount(2);
  await expect(owner.locator('option[value="worker-1"]')).toHaveText("Team member");
  await expect(owner.locator("option", { hasText: "Other team" })).toHaveCount(0);
  await expect(page.getByRole("button", { name: "Assign selected" })).toBeDisabled();
  await page.getByRole("checkbox", { name: "Select Call customer" }).check();
  await page.getByRole("button", { name: "Round robin" }).click();
  await expect.poll(() => submittedTeam).toBe("team-1");
});
