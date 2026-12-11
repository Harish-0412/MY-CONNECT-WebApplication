import { expect, test } from "@playwright/test";

const base = ["workspace.read", "directory.read", "crm.read", "notification.read", "schedule.read", "telephony.read", "telephony.call"];
const permissions = {
  employee: base,
  team_leader: [...base, "structure.read", "crm.assign", "schedule.manage", "telephony.dispositions.resolve", "telephony.tasks.manage"],
  branch_admin: [...base, "structure.read", "teams.manage", "workforce.manage", "crm.intake", "crm.import", "crm.assign", "privacy.read", "privacy.manage", "notification.manage", "schedule.manage", "workflow.override", "telephony.dispositions.resolve", "telephony.tasks.manage"],
  super_admin: [...base, "structure.read", "organization.manage", "branches.manage", "teams.manage", "workforce.manage", "governance.manage", "governance.audit.read", "crm.intake", "crm.import", "crm.assign", "privacy.read", "privacy.manage", "notification.manage", "schedule.manage", "workflow.override", "telephony.dispositions.resolve", "telephony.tasks.manage"],
} as const;

const emptyDashboard = {
  timezone: "Asia/Kolkata",
  people: { total: 1, active: 1, invited: 0, offboarded: 0, roles: [{ role: "employee", total: 1 }] },
  structure: { branches: 1, departments: 1, teams: 1 },
  enquiries: {
    total: 0,
    contacts: 0,
    activity: Array.from({ length: 14 }, (_, index) => ({
      date: new Date(Date.now() - (13 - index) * 86400000).toISOString().slice(0, 10),
      count: 0,
    })),
    recent: [],
  },
  operations: {
    leads_in_scope: 0,
    unassigned_leads: 0,
    tasks_due_today: 0,
    overdue_tasks: 0,
    active_calls: 0,
    pending_dispositions: 0,
    leads: [],
    tasks: [],
    recent_calls: [],
    calling_health: { calls_today: 0, answered_today: 0, missed_or_failed_today: 0, active_calls: 0, pending_dispositions: 0 },
    alerts: { pending_invitations: 0, open_privacy_requests: 0, recent_audit_count: 0, recent_audit: [], unread_notifications: 0, recent_notifications: [] },
    breakdowns: { branches: [], teams: [], members: [] },
  },
};

async function setupRole(page: import("@playwright/test").Page, role: keyof typeof permissions, dashboardOverride?: object) {
  await page.addInitScript((r) => {
    window.localStorage.setItem(`my-connect:dashboard-tour:v2:done:emp-${r}:${r}`, "1");
  }, role);
  await page.context().addCookies([{ name: "my_connect_session", value: "test", domain: "localhost", path: "/" }]);
  await page.route("**/api/v1/**", async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === "/api/v1/me") {
      return route.fulfill({
        json: {
          data: {
            employee_id: `emp-${role}`,
            name: `Test ${role}`,
            role,
            firebase_uid: `uid-${role}`,
            mfa_enrollment_required: false,
            scope: {
              organization_id: "org",
              organization_name: "Acme Connect",
              branch_id: role === "super_admin" ? null : "branch-1",
              branch_name: role === "super_admin" ? null : "Bengaluru",
              team_id: role === "employee" || role === "team_leader" ? "team-1" : null,
              team_name: role === "employee" || role === "team_leader" ? "Intake" : null,
            },
            permissions: permissions[role],
          },
        },
      });
    }
    if (path === "/api/v1/dashboard") {
      return route.fulfill({
        json: {
          data: {
            ...emptyDashboard,
            structure: role === "employee" ? null : emptyDashboard.structure,
            ...dashboardOverride,
          },
        },
      });
    }
    if (path === "/api/v1/workspace" || path === "/api/v1/crm/contacts" || path === "/api/v1/crm/queues"
      || path === "/api/v1/telephony/calls" || path === "/api/v1/telephony/tasks"
      || path === "/api/v1/telephony/dispositions/pending" || path === "/api/v1/notifications") {
      return route.fulfill({ json: { data: [], meta: { page: 1, per_page: 25, total: 0, active_call_id: null, pending_dispositions: 0 } } });
    }
    if (path === "/api/v1/notifications/unread-count") return route.fulfill({ json: { data: { unread_count: 0 } } });
    if (path === "/api/v1/telephony/admission-context") {
      return route.fulfill({
        json: {
          data: {
            timezone: "Asia/Kolkata",
            manual_dial_allowed: false,
            active_call_id: null,
            pending_dispositions: 0,
            employee_daily_used: 0,
            employee_daily_limit: 150,
            account_active_outbound: 0,
            account_outbound_capacity: 8,
            reserved_inbound_headroom: 2,
          },
        },
      });
    }
    if (path === "/api/v1/telephony/availability") {
      return route.fulfill({
        json: {
          data: {
            my_availability: { employee_id: `emp-${role}`, name: `Test ${role}`, role, branch_id: "branch-1", team_id: "team-1", status: "available", stored_status: "available", on_call: false, stale: false, heartbeat_at: new Date().toISOString(), pending_dispositions: 0, endpoint_configured: true, routable: true },
            traffic: { provider: "fake", incoming_number: null, outgoing_number: null, account_max_concurrency: 10, reserved_inbound_headroom: 2, outbound_ceiling: 8, outbound_capacity: 8, active_outbound: 0, active_inbound: 0, active_calls: 0, inbound_headroom_free: 10, outbound_slots_free: 8, branch_max_concurrency: 5, branches: [] },
            roster: [],
            snapshot: { generated_at: new Date().toISOString(), ttl_seconds: 90, branch_count: 1, employee_count: 1 },
          },
        },
      });
    }
    if (path === "/api/v1/capabilities") {
      return route.fulfill({ json: { data: { workforce_stream: false, telephony_provider: "fake", telephony_simulation: false } } });
    }
    return route.fulfill({ status: 404, json: {} });
  });
}

test("employee sees My leads, My callbacks, Recent calls, Inbox and a clear No work assigned yet empty state", async ({ page }) => {
  await setupRole(page, "employee");
  await page.goto("/#workspace/my-work");
  const nav = page.getByRole("navigation", { name: "Workspace", exact: true });
  for (const label of ["Overview", "My leads", "My callbacks", "Recent calls", "Inbox"]) {
    await expect(nav.getByRole("link", { name: label })).toBeVisible();
  }
  await expect(nav.getByRole("link", { name: "Branches" })).toHaveCount(0);
  await expect(nav.getByRole("link", { name: "Governance" })).toHaveCount(0);
  await expect(nav.getByRole("link", { name: "Audit" })).toHaveCount(0);
  await expect(page.getByRole("heading", { name: "No work assigned yet" })).toBeVisible();
  await expect(page.getByRole("heading", { name: "Active accounts" })).toHaveCount(0);

  await nav.getByRole("link", { name: "My leads" }).click();
  await expect(page.getByRole("heading", { name: "My leads", level: 1 })).toBeVisible();
  await expect(page.getByText(/No leads assigned to you yet/)).toBeVisible();

  await nav.getByRole("link", { name: "My callbacks" }).click();
  await expect(page.getByRole("heading", { name: "My callbacks", level: 1 })).toBeVisible();
  await expect(page.getByText(/No callbacks assigned to you yet/)).toBeVisible();

  await nav.getByRole("link", { name: "Recent calls" }).click();
  await expect(page.getByRole("heading", { name: "Recent calls", level: 1 })).toBeVisible();
  await expect(page.getByText(/No call sessions recorded for your account yet/)).toBeVisible();
});

test("team leader sees Team queue and Team calls navigation plus member workload", async ({ page }) => {
  await setupRole(page, "team_leader", {
    operations: {
      ...emptyDashboard.operations,
      breakdowns: {
        branches: [],
        teams: [],
        members: [{ employee_id: "neha", name: "Neha Menon", role: "employee", team_id: "team-1", assigned_leads: 3, open_tasks: 2, overdue_tasks: 1, pending_dispositions: 0, calls_today: 4, answered_today: 3 }],
      },
    },
  });
  await page.goto("/#workspace/team-leader");
  const nav = page.getByRole("navigation", { name: "Workspace", exact: true });
  await expect(nav.getByRole("link", { name: "Team queue" })).toBeVisible();
  await expect(nav.getByRole("link", { name: "Team calls" })).toBeVisible();
  await expect(nav.getByRole("link", { name: "Staff" })).toHaveCount(0);
  await expect(page.getByRole("cell", { name: "Neha Menon" }).or(page.getByRole("rowheader", { name: "Neha Menon" }))).toBeVisible();
});

test("branch admin sees Staff, Assignments and Branch reports", async ({ page }) => {
  await setupRole(page, "branch_admin", {
    operations: {
      ...emptyDashboard.operations,
      breakdowns: {
        branches: [],
        teams: [{ id: "team-1", name: "Intake", branch_id: "branch-1", member_count: 2, leads_total: 5, unassigned_leads: 1, overdue_tasks: 1, active_calls: 0, pending_dispositions: 1 }],
        members: [],
      },
    },
  });
  await page.goto("/#workspace/branch-admin");
  const nav = page.getByRole("navigation", { name: "Workspace", exact: true });
  for (const label of ["Overview", "Staff", "Assignments", "Branch reports"]) {
    await expect(nav.getByRole("link", { name: label })).toBeVisible();
  }
  await expect(nav.getByRole("link", { name: "Governance" })).toHaveCount(0);
  await nav.getByRole("link", { name: "Branch reports" }).click();
  await expect(page.getByRole("heading", { name: "Bengaluru operational report" })).toBeVisible();
  await expect(page.getByRole("rowheader", { name: "Intake" })).toBeVisible();
});

test("super admin sees Branches, Governance, Audit and Organization reporting", async ({ page }) => {
  await setupRole(page, "super_admin", {
    operations: {
      ...emptyDashboard.operations,
      breakdowns: {
        branches: [{ id: "branch-1", name: "Bengaluru", leads_total: 8, unassigned_leads: 2, overdue_tasks: 1, active_calls: 1, calls_today: 6, answered_today: 5, pending_dispositions: 1, active_staff: 4, invited_staff: 1 }],
        teams: [],
        members: [],
      },
    },
  });
  await page.goto("/#workspace/super-admin");
  const nav = page.getByRole("navigation", { name: "Workspace", exact: true });
  for (const label of ["Overview", "Branches", "Governance", "Audit", "Organization reporting"]) {
    await expect(nav.getByRole("link", { name: label })).toBeVisible();
  }
  await nav.getByRole("link", { name: "Organization reporting" }).click();
  await expect(page.getByRole("heading", { name: "Acme Connect operational report" })).toBeVisible();
  await expect(page.getByRole("rowheader", { name: "Bengaluru" })).toBeVisible();
});

test("dashboard tolerates missing operations payload from an older backend deploy", async ({ page }) => {
  await setupRole(page, "super_admin", { operations: undefined });
  await page.goto("/#workspace/super-admin");
  await expect(page.getByRole("heading", { name: "Organization workspace" })).toBeVisible();
  await expect(page.getByRole("heading", { name: "Every branch, one clear view" })).toBeVisible();
});
