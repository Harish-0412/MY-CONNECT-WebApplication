import { AxeBuilder } from "@axe-core/playwright";
import { expect, test } from "@playwright/test";

const roles = [
  { id: "anika", title: "Organization workspace", visible: "Kabir Shah", hidden: "Unknown employee", count: 11 },
  { id: "mira", title: "Branch workspace", visible: "Rohan Das", hidden: "Sana Patil", count: 5 },
  { id: "arjun", title: "Team workspace", visible: "Neha Menon", hidden: "Rohan Das", count: 3 },
  { id: "neha", title: "My workspace", visible: "Neha Menon", hidden: "Arjun Nair", count: 1 },
];

for (const role of roles) {
  test(role.title + " uses the same scope in preview and in a browser session", async ({ page }) => {
    await page.goto("/demo");
    const identity = page.getByLabel("Demo identity");
    await identity.selectOption(role.id);
    await page.getByRole("button", { name: "Preview", exact: true }).click();
    const directory = page.getByRole("table", { name: "Workspace directory" });
    const heading = page.getByRole("heading", { name: role.title, exact: true });
    await expect(heading).toBeVisible();
    await expect(directory.getByRole("row")).toHaveCount(role.count + 1);
    await expect(directory.getByRole("rowheader", { name: role.visible })).toBeVisible();
    await expect(directory.getByRole("rowheader", { name: role.hidden })).toHaveCount(0);

    const response = page.waitForResponse((res) =>
      res.url().includes("/api/v1/workspace?") && res.request().method() === "GET" && res.ok(),
    );
    await page.getByRole("button", { name: "Use API session" }).click();
    expect((await (await response).json()).data).toHaveLength(role.count);
    await expect(page.getByRole("status")).toHaveText("API session");
    await expect(heading).toBeVisible();
    await expect(directory.getByRole("rowheader", { name: role.hidden })).toHaveCount(0);
    const cookie = (await page.context().cookies()).find(({ name }) => name === "my_connect_session");
    expect(cookie?.httpOnly).toBe(true);
    expect(cookie?.sameSite).toBe("Lax");

    await page.reload();
    await expect(page.getByRole("status")).toHaveText("API session");
    await expect(heading).toBeVisible();
    await page.getByRole("button", { name: "Sign out to preview" }).click();
    await expect(page.getByRole("status")).toHaveText("Fixture preview");
    const anonymous = await page.request.get("/api/v1/me", { headers: { Accept: "application/json" } });
    expect(anonymous.status()).toBe(401);
  });
}

test("CSRF and offboarded login are enforced by the API", async ({ request, baseURL }) => {
  const headers = { Accept: "application/json", Origin: baseURL! };
  const issued = await request.get("/sanctum/csrf-cookie", { headers });
  expect(issued.status()).toBe(204);
  const invalid = await request.post("/api/v1/demo/session", { headers, data: { employee_id: "anika" } });
  expect(invalid.status()).toBe(419);
  expect((await invalid.json()).error.code).toBe("CSRF_TOKEN_MISMATCH");

  const cookie = (await request.storageState()).cookies.find(({ name }) => name === "XSRF-TOKEN");
  expect(cookie).toBeDefined();
  const denied = await request.post("/api/v1/demo/session", {
    headers: { ...headers, "X-XSRF-TOKEN": decodeURIComponent(cookie!.value) },
    data: { employee_id: "tara" },
  });
  expect(denied.status()).toBe(403);
  expect((await denied.json()).error.code).toBe("FORBIDDEN");
});

test("the mobile workspace has keyboard navigation and no detected accessibility violations", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 780 });
  await page.goto("/demo");
  await page.keyboard.press("Tab");
  await expect(page.getByRole("link", { name: "Skip to workspace" })).toBeFocused();
  await page.keyboard.press("Enter");
  await expect(page.getByRole("main")).toBeFocused();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(375);
  const results = await new AxeBuilder({ page }).withTags(["wcag2a", "wcag2aa", "wcag21a", "wcag21aa"]).analyze();
  expect(results.violations).toEqual([]);
});
