import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Page } from "@playwright/test";
import { buildSync } from "esbuild";
import { readdirSync, readFileSync } from "node:fs";

/**
 * Supplier service acceptance on a purchase order (ADR 0149, docs/domain/supplier-service-acceptance.md). The duties ship STAGED, so no real user can reach
 * this yet; the API is mocked and the section is mounted on its own. The server's tests own the rules; this checks the screen shows quantities only,
 * follows the server's `can` flags, sends exact keyed intents and keeps a refused correction visible.
 */
const script = buildSync({
  entryPoints: [new URL("./fixtures/service-acceptance.tsx", import.meta.url).pathname],
  bundle: true,
  platform: "browser",
  format: "iife",
  jsx: "automatic",
  write: false,
  define: { "process.env.NODE_ENV": JSON.stringify("test") },
}).outputFiles[0]!.text;
const assets = new URL("../../main/dist/assets/", import.meta.url);
const css = readdirSync(assets)
  .filter((n) => n.endsWith(".css"))
  .map((n) => readFileSync(new URL(n, assets), "utf8"))
  .join("\n");
const time = "2026-12-10T09:00:00.000000Z";
const person = { id: 3, name: "Sana Site" };

function payload(can: { record: boolean; decide: boolean }) {
  return {
    data: {
      purchase_order_id: 42,
      status: "ISSUED",
      can,
      lines: [
        {
          id: 7, line_number: 1, item_code: "HIRE-SCAF", description: "Scaffold hire", unit: "day",
          ordered_qty: "10.0000", short_closed_qty: "0.0000", pending_qty: "3.0000", accepted_qty: "4.0000",
          disputed_qty: "0.0000", rejected_qty: "1.0000", open_qty: "3.0000",
          records: [
            {
              id: 11, performed_qty: "5.0000", performed_from: "2026-12-01", performed_to: "2026-12-05", supplier_reference: "SES-1", note: null,
              recorded_by: person, recorded_at: time, state: "DECIDED", effective_decision_id: 22,
              decisions: [
                { id: 21, supersedes_decision_id: null, accepted_qty: "3.0000", disputed_qty: "2.0000", rejected_qty: "0.0000", reason: "Two days disputed", decided_by: person, decided_at: time, is_effective: false },
                { id: 22, supersedes_decision_id: 21, accepted_qty: "4.0000", disputed_qty: "0.0000", rejected_qty: "1.0000", reason: "Dispute settled", decided_by: person, decided_at: time, is_effective: true },
              ],
            },
            {
              id: 12, performed_qty: "3.0000", performed_from: "2026-12-08", performed_to: null, supplier_reference: null, note: "Weekend work",
              recorded_by: person, recorded_at: time, state: "PENDING", effective_decision_id: null, decisions: [],
            },
          ],
        },
      ],
    },
  };
}

async function mount(page: Page, opts: { duties?: string; can?: { record: boolean; decide: boolean }; width?: number; dark?: boolean; stale?: boolean } = {}) {
  const calls: { method: string; path: string; body: Record<string, unknown> | null }[] = [];
  await page.setViewportSize({ width: opts.width ?? 1280, height: 900 });
  await page.route("**/*", async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.resourceType() === "document")
      return route.fulfill({ contentType: "text/html", body: '<!doctype html><html lang="en"><head><title>Service acceptance test</title></head><body><div id="root"></div></body></html>' });
    if (url.pathname.startsWith("/api/v1/purchase-orders/42/service-acceptance")) {
      calls.push({ method: request.method(), path: url.pathname, body: request.postDataJSON() ?? null });
      if (request.method() === "GET") return route.fulfill({ json: payload(opts.can ?? { record: true, decide: true }) });
      if (url.pathname.endsWith("/decisions") && opts.stale)
        return route.fulfill({ status: 409, json: { message: "Stale", reason_code: "STALE_DECISION", errors: { expected_head_decision_id: ["Stale"] } } });
      return route.fulfill({ status: 201, json: { data: { id: 99 } } });
    }
    return route.abort();
  });
  await page.goto(`http://acceptance.test:48888/?duties=${opts.duties ?? "view,record,decide"}`);
  await page.addStyleTag({ content: css });
  if (opts.dark) await page.evaluate(() => document.documentElement.classList.add("dark"));
  await page.addScriptTag({ content: script });
  return calls;
}

test("without an acceptance duty nothing is shown and nothing is requested", async ({ page }) => {
  const calls = await mount(page, { duties: "" });
  await page.waitForTimeout(300);
  await expect(page.getByTestId("service-acceptance")).toHaveCount(0);
  expect(calls).toHaveLength(0);
});

test("a reader sees quantities and the full correction history, no money and no actions", async ({ page }) => {
  await mount(page, { duties: "view", can: { record: false, decide: false } });
  const section = page.getByTestId("service-acceptance");
  await expect(section.getByRole("heading", { name: "Service acceptance" })).toBeVisible();
  await expect(section).toContainText("Line 1 · Scaffold hire");
  await expect(section).toContainText("Awaiting decision3 day");
  await expect(section).toContainText("Still open3 day");
  await expect(section.getByText(/Correction by Sana Site.*current.*Dispute settled/)).toBeVisible();
  await expect(section.getByText(/Decision by Sana Site.*superseded.*Two days disputed/)).toBeVisible();
  await expect(section.getByRole("button")).toHaveCount(0);
  await expect(section).not.toContainText(/price|amount|PKR|USD/i);
});

test("recording sends one keyed intent with the period and reference", async ({ page }) => {
  const calls = await mount(page);
  await page.getByRole("button", { name: "Record performed" }).click();
  const form = page.getByRole("form", { name: "Record performed work" });
  await form.getByLabel("Performed (day)").fill("2");
  await form.getByLabel("Supplier reference (optional)").fill("SES-2");
  await form.getByRole("button", { name: "Record" }).click();
  await expect.poll(() => calls.filter((c) => c.method === "POST").length).toBe(1);
  const sent = calls.find((c) => c.method === "POST")!;
  expect(sent.path).toBe("/api/v1/purchase-orders/42/service-acceptance/lines/7/records");
  expect(sent.body).toMatchObject({ performed_qty: "2", supplier_reference: "SES-2", performed_to: null });
  expect(String(sent.body?.request_key)).not.toBe("");
  expect(String(sent.body?.performed_from)).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  await expect(form).toHaveCount(0);
});

test("a dispute needs a reason and a first decision names no earlier head", async ({ page }) => {
  const calls = await mount(page);
  const pending = page.getByTestId("service-record-12");
  await pending.getByRole("button", { name: "Decide" }).click();
  const form = pending.getByRole("form", { name: "Decide" });
  await form.getByLabel("Accepted").fill("2");
  await form.getByLabel("Disputed").fill("1");
  const save = form.getByRole("button", { name: "Save decision" });
  await expect(save).toBeDisabled();
  await form.getByLabel("Reason").fill("One day not evidenced");
  await save.click();
  await expect.poll(() => calls.filter((c) => c.method === "POST").length).toBe(1);
  expect(calls.find((c) => c.method === "POST")!.body).toMatchObject({
    accepted_qty: "2", disputed_qty: "1", rejected_qty: "0", reason: "One day not evidenced", expected_head_decision_id: null,
  });
});

test("a stale correction stays open with a clear message and reloads the record", async ({ page }) => {
  const calls = await mount(page, { stale: true });
  const decided = page.getByTestId("service-record-11");
  await decided.getByRole("button", { name: "Correct decision" }).click();
  const form = decided.getByRole("form", { name: "Correct decision" });
  await form.getByLabel("Accepted").fill("5");
  await form.getByLabel("Rejected").fill("0");
  await form.getByLabel("Reason").fill("Rejected day was done");
  await form.getByRole("button", { name: "Save correction" }).click();
  await expect(form.getByRole("alert")).toContainText("Someone decided or corrected this record");
  expect(calls.find((c) => c.method === "POST")!.body).toMatchObject({ expected_head_decision_id: 22 });
  await expect.poll(() => calls.filter((c) => c.method === "GET").length).toBeGreaterThan(1);
});

for (const dark of [false, true]) {
  test(`phone width has no horizontal overflow and passes accessibility checks (${dark ? "dark" : "light"})`, async ({ page }) => {
    await mount(page, { width: 375, dark });
    await page.getByRole("button", { name: "Record performed" }).click();
    await expect(page.getByRole("form", { name: "Record performed work" })).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(0);
    const results = await new AxeBuilder({ page }).include('[data-testid="service-acceptance"]').analyze();
    expect(results.violations).toEqual([]);
  });
}
