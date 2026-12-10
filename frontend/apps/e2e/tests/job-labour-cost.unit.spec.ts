import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Page } from "@playwright/test";
import { buildSync } from "esbuild";
import { readdirSync, readFileSync } from "node:fs";

const script = buildSync({
  entryPoints: [
    new URL("./fixtures/job-operations.tsx", import.meta.url).pathname,
  ],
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
const time = "2026-12-10T10:00:00.000000Z";
const writer = [
  "job.labour.record",
  "job.labour.amount.declare",
  "job.labour.recognise",
  "job.labour.correct",
];
const all = ["job.view", "job.cost.view", ...writer];

type Revision = Record<string, unknown> & {
  revision_no: number;
  kind: string;
  amount: string | null;
  recognised_at: string | null;
};
const revision = (patch: Partial<Revision> = {}): Revision => ({
  revision_no: 1,
  fingerprint: "a".repeat(64),
  kind: "RECORD",
  amount: "12000.0000",
  occurred_from: "2026-12-01",
  occurred_to: "2026-12-05",
  basis: "Crew of three, site week one",
  source_reference:
    "TS-0042-a-very-long-reference-without-any-spaces-to-wrap-on-0000001",
  reason: null,
  recorded_at: time,
  recorded_by: "Sam Surveyor",
  recognised_at: null,
  recognised_by: null,
  adjustment: null,
  ...patch,
});

async function mount(
  page: Page,
  opts: {
    duties?: string[];
    state?: string;
    held?: boolean;
    width?: number;
    dark?: boolean;
    entry?: "none" | "pending" | "recognised";
    fail?: "load" | "once" | "stale";
  } = {},
) {
  const requests: { method: string; path: string; body: any }[] = [];
  const entries: Revision[][] =
    (opts.entry ?? "none") === "none"
      ? []
      : [
          [
            revision(
              opts.entry === "recognised"
                ? { recognised_at: time, recognised_by: "Ria Reviewer" }
                : {},
            ),
          ],
        ];
  let failed = false;
  const projection = () => {
    let known: number | null = null;
    let pending: number | null = null;
    let pendingCount = 0;
    const rows = entries.map((history, i) => {
      const latest = history.at(-1)!;
      const effective = history.filter((r) => r.recognised_at).at(-1);
      const counted = effective?.kind === "VOID" ? undefined : effective;
      if (counted) known = (known ?? 0) + Number(counted.amount);
      if (!latest.recognised_at) {
        pendingCount++;
        if (latest.amount) pending = (pending ?? 0) + Number(latest.amount);
      }
      return {
        id: i + 1,
        source_no: i + 1,
        status: latest.recognised_at
          ? latest.kind === "VOID"
            ? "VOIDED"
            : "RECOGNISED"
          : latest.kind === "VOID"
            ? "VOID_PENDING"
            : counted
              ? "CORRECTION_PENDING"
              : "PENDING",
        effective_amount: counted?.amount ?? null,
        effective_revision_no: counted?.revision_no ?? null,
        revisions: history,
      };
    });
    const money = (v: number | null) => (v === null ? null : v.toFixed(4));
    return {
      job_id: 7,
      currency: "PKR",
      cost_sequence: 1,
      coverage: "UNASSESSED",
      known_actual: money(known),
      pending_subtotal: money(pending),
      pending_count: pendingCount,
      entries: rows,
    };
  };
  await page.setViewportSize({ width: opts.width ?? 1280, height: 900 });
  await page.route("**/*", async (route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    if (route.request().resourceType() === "document")
      return route.fulfill({
        contentType: "text/html",
        body: '<!doctype html><html lang="en"><head><title>Labour cost test</title></head><body><div id="root"></div></body></html>',
      });
    if (!url.pathname.startsWith("/api/v1/jobs")) return route.abort();
    const body = method === "POST" ? route.request().postDataJSON() : null;
    requests.push({ method, path: url.pathname, body });
    if (url.pathname.includes("/labour-costs")) {
      if (method === "GET")
        return opts.fail === "load"
          ? route.fulfill({ status: 500, json: { message: "Server error" } })
          : route.fulfill({ json: { data: projection() } });
      if (opts.fail === "once" && !failed) {
        failed = true;
        return route.fulfill({ status: 503, json: { message: "Try later" } });
      }
      if (opts.fail === "stale")
        return route.fulfill({
          status: 422,
          json: {
            message: "The labour cost entry changed since it was loaded.",
            reason_code: "LABOUR_REVISION_STALE",
          },
        });
      const mark = body.recognise
        ? { recognised_at: time, recognised_by: "Operator" }
        : {};
      const source = /labour-costs\/(\d+)\//.exec(url.pathname)?.[1];
      if (!source) entries.push([revision({ ...body, ...mark })]);
      else {
        const history = entries[Number(source) - 1]!;
        if (url.pathname.endsWith("/recognise")) {
          const previous = history.filter((r) => r.recognised_at).at(-1);
          const latest = history.at(-1)!;
          Object.assign(latest, {
            recognised_at: time,
            recognised_by: "Operator",
            adjustment: previous
              ? (Number(latest.amount) - Number(previous.amount)).toFixed(4)
              : null,
          });
        } else
          history.push(
            revision({
              amount: null,
              occurred_from: null,
              occurred_to: null,
              basis: null,
              source_reference: null,
              ...body,
              revision_no: history.length + 1,
              ...mark,
            }),
          );
      }
      return route.fulfill({
        json: { data: { source_id: 1, replayed: false } },
      });
    }
    if (url.pathname.endsWith("/history"))
      return route.fulfill({
        json: {
          data: [],
          meta: { current_page: 1, per_page: 25, total: 0, last_page: 1 },
        },
      });
    const summary = {
      id: 7,
      number: "JOB-007",
      description: "Inspect roof",
      state: opts.state ?? "ACTIVE",
      responsible_member: null,
      has_open_hold: opts.held ?? false,
      created_at: time,
      released_at: time,
      started_at: time,
    };
    if (url.pathname === "/api/v1/jobs/7")
      return route.fulfill({
        json: {
          data: {
            ...summary,
            baseline: null,
            assignment: null,
            default_activity: null,
            open_holds: [],
            completion: null,
            closeout: null,
          },
        },
      });
    return route.fulfill({
      json: {
        data: [summary],
        meta: { current_page: 1, per_page: 25, total: 1, last_page: 1 },
      },
    });
  });
  const query = new URLSearchParams({
    duties: (opts.duties ?? all).join(","),
    mode: opts.dark ? "dark" : "light",
  });
  await page.goto(`http://jobs.test:48888/jobs/7?${query}`);
  await page.addStyleTag({ content: css });
  await page.addScriptTag({ content: script });
  return requests;
}

const section = (page: Page) =>
  page.getByRole("region", { name: "Labour cost", exact: true });
const writes = (requests: { method: string; body: any; path: string }[]) =>
  requests.filter((r) => r.method === "POST");
async function typeDate(page: Page, name: string, day: string) {
  const group = page.getByRole("group", { name, exact: true });
  await group.getByRole("spinbutton", { name: "Month" }).fill("12");
  await group.getByRole("spinbutton", { name: "Day" }).fill(day);
  await group.getByRole("spinbutton", { name: "Year" }).fill("2026");
  await group.getByRole("spinbutton", { name: "Year" }).press("Tab");
}

test("without the cost duty there is no section and no cost request", async ({
  page,
}) => {
  const requests = await mount(page, { duties: ["job.view", ...writer] });
  await expect(
    page.getByRole("heading", { name: "Job history" }),
  ).toBeVisible();
  await expect(section(page)).toHaveCount(0);
  expect(requests.filter((r) => r.path.includes("labour"))).toHaveLength(0);
});

test("empty is not zero; record, recognise, correct and void keep the figures apart", async ({
  page,
}) => {
  const requests = await mount(page);
  const labour = section(page);
  await expect(
    labour.getByText("No labour cost recorded — this is not zero."),
  ).toBeVisible();
  await labour.getByRole("button", { name: "Add labour cost" }).click();
  const sheet = page.getByRole("dialog", { name: "Add labour cost" });
  await sheet.getByRole("button", { name: "Save labour cost" }).click();
  await expect(sheet.getByText("Amount is required")).toBeVisible();
  expect(writes(requests)).toHaveLength(0);
  await sheet.getByLabel("Amount (PKR)").fill("12000");
  await typeDate(page, "Work from", "01");
  await typeDate(page, "Work to", "05");
  await sheet.getByLabel("Basis").fill("Crew of three");
  await sheet.getByRole("button", { name: "Save labour cost" }).click();
  await expect(sheet).toHaveCount(0);
  expect(writes(requests)[0]!.body).toMatchObject({
    amount: "12000",
    currency: "PKR",
    occurred_from: "2026-12-01",
    occurred_to: "2026-12-05",
    recognise: false,
  });
  await expect(labour.getByTestId("labour-recognised")).toHaveText(
    "Nothing recognised",
  );
  await expect(labour.getByTestId("labour-pending")).toContainText("12,000.00");

  await labour.getByRole("button", { name: "Recognise", exact: true }).click();
  await page.getByRole("button", { name: "Recognise cost" }).click();
  await expect(labour.getByTestId("labour-recognised")).toContainText(
    "12,000.00",
  );
  await expect(labour.getByTestId("labour-pending")).toHaveText(
    "Nothing waiting",
  );

  await labour.getByRole("button", { name: "Correct or void" }).click();
  const correct = page.getByRole("dialog", { name: "Correct labour cost" });
  await correct.getByLabel("Amount (PKR)").fill("10000");
  await correct.getByLabel("Reason for the change").fill("Timesheet was wrong");
  await correct.getByRole("button", { name: "Save labour cost" }).click();
  await expect(labour.getByText("Correction pending")).toBeVisible();
  await expect(labour.getByTestId("labour-recognised")).toContainText(
    "12,000.00",
  );
  await expect(labour.getByTestId("labour-pending")).toContainText("10,000.00");
  await labour.getByRole("button", { name: "Recognise", exact: true }).click();
  await page.getByRole("button", { name: "Recognise cost" }).click();
  await labour.getByText("History (2)").click();
  await expect(labour.getByText(/-2,000\.00/)).toBeVisible();

  await labour.getByRole("button", { name: "Correct or void" }).click();
  await correct.getByLabel(/Void this entry/).click();
  await expect(correct.getByLabel("Amount (PKR)")).toHaveCount(0);
  await correct.getByLabel("Reason for the change").fill("Wrong Job");
  await correct.getByLabel("Recognise now as a real Job cost").click();
  await correct.getByRole("button", { name: "Save labour cost" }).click();
  await expect(labour.getByText("Voided", { exact: true })).toBeVisible();
  const voided = writes(requests).at(-1)!.body;
  expect(voided).toMatchObject({ kind: "VOID", recognise: true });
  expect(voided.amount).toBeUndefined();
});

test("an unconfirmed save retries the very same request", async ({ page }) => {
  const requests = await mount(page, { entry: "pending", fail: "once" });
  await section(page)
    .getByRole("button", { name: "Recognise", exact: true })
    .click();
  await page.getByRole("button", { name: "Recognise cost" }).click();
  await page.getByRole("button", { name: "Retry original request" }).click();
  await expect(section(page).getByTestId("labour-recognised")).toContainText(
    "12,000.00",
  );
  const sent = writes(requests);
  expect(sent).toHaveLength(2);
  expect(sent[1]!.body).toEqual(sent[0]!.body);
});

test("a stale entry shows the refusal", async ({ page }) => {
  await mount(page, { entry: "pending", fail: "stale" });
  await section(page)
    .getByRole("button", { name: "Recognise", exact: true })
    .click();
  await page.getByRole("button", { name: "Recognise cost" }).click();
  await expect(page.getByRole("alert")).toContainText(
    "The latest entry has been loaded",
  );
});

test("held, closed, reader-only and failed loads", async ({ page }) => {
  await mount(page, { entry: "pending", held: true });
  await expect(
    section(page).getByRole("button", { name: "Recognise", exact: true }),
  ).toBeDisabled();
  await expect(
    section(page).getByRole("button", { name: "Add labour cost" }),
  ).toBeVisible();
  await page.unrouteAll();
  await mount(page, { entry: "recognised", state: "CLOSED" });
  await expect(
    section(page).getByText("This Job is closed, so labour cost is read-only."),
  ).toBeVisible();
  await expect(section(page).getByRole("button")).toHaveCount(0);
  await page.unrouteAll();
  await mount(page, {
    entry: "pending",
    duties: ["job.view", "job.cost.view"],
  });
  await expect(section(page).getByTestId("labour-pending")).toBeVisible();
  await expect(section(page).getByRole("button")).toHaveCount(0);
  await page.unrouteAll();
  await mount(page, { fail: "load" });
  await expect(
    section(page).getByRole("button", { name: "Try again" }),
  ).toBeVisible();
});

for (const dark of [false, true])
  test(`320px section and sheet, ${dark ? "dark" : "light"}`, async ({
    page,
  }, info) => {
    await mount(page, { width: 320, dark, entry: "recognised" });
    const noOverflow = async () =>
      expect(
        await page
          .getByRole("dialog")
          .last()
          .evaluate((el) => {
            const box = el.getBoundingClientRect();
            return Math.max(
              box.right - innerWidth,
              el.scrollWidth - el.clientWidth,
              ...[...el.querySelectorAll("*")].map(
                (child) => child.scrollWidth - el.clientWidth,
              ),
            );
          }),
      ).toBeLessThanOrEqual(0);
    const noSeriousViolations = async () => {
      const results = await new AxeBuilder({ page }).analyze();
      expect(
        results.violations.filter((v) =>
          ["serious", "critical"].includes(v.impact ?? ""),
        ),
      ).toEqual([]);
    };
    await section(page).getByText("History (1)").click();
    await section(page).scrollIntoViewIfNeeded();
    await noOverflow();
    await noSeriousViolations();
    await page.screenshot({ path: info.outputPath("section.png") });
    await section(page)
      .getByRole("button", { name: "Add labour cost" })
      .click();
    const sheet = page.getByRole("dialog", { name: "Add labour cost" });
    await expect
      .poll(async () => (await sheet.boundingBox())?.x)
      .toBeLessThanOrEqual(1);
    await noOverflow();
    await noSeriousViolations();
    await page.screenshot({ path: info.outputPath("sheet.png") });
    if (dark) await expect(page.locator("html")).toHaveClass(/dark/);
  });
