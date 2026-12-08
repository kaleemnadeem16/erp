import AxeBuilder from "@axe-core/playwright";
import { expect, test, type APIRequestContext, type Page } from "@playwright/test";
import { api, openAs, recordApi } from "./real-backend/mount";
import { world, type WorldUser } from "./real-backend/world";

// Assign -> Start -> Hold -> Resolve -> Complete -> Assess closeout -> Close, in a real browser against THIS checkout's actual Laravel application and a private database
// (docs/architecture/real-backend-browser-tests.md, screen contract docs/domain/job-execution-ui.md). Nothing is intercepted. Each Job was released by the world builder
// through the real Sales Actions.

const w = () => world();
const dialog = (page: Page) => page.getByRole("dialog");
const confirmBox = (page: Page) => dialog(page).locator("#job-command-confirm");
const submit = (page: Page, label: string) => dialog(page).getByRole("button", { name: label, exact: true });

/** A command-only employee: the task entry for a known Job reference. */
async function openOperation(page: Page, user: WorldUser, job: number, operation: string) {
  await openAs(page, user, `/job-operations?job=${job}&operation=${operation}`);
  await page.getByRole("button", { name: "Review Job operation" }).click();
  await expect(dialog(page)).toBeVisible();
}
async function fromDetail(page: Page, label: string) {
  await page.getByRole("button", { name: label, exact: true }).click();
  await expect(dialog(page)).toBeVisible();
}
async function jobData(request: APIRequestContext, user: WorldUser, job: number) {
  const r = await api(request, user, "GET", `/jobs/${job}`);
  expect(r.status).toBe(200);
  return r.body.data as { state: string; has_open_hold: boolean; open_holds: { reason: string }[]; assignment: { member_id: number } | null };
}
const generation = async (request: APIRequestContext, user: WorldUser, job: number, operation: string) =>
  ((await api(request, user, "GET", `/jobs/${job}/operation-context?operation=${operation}`)).body.data as { generation: number }).generation;

test("the whole execution journey: assign, start by the assignee only, hold, resolve, complete with attestation, assess, close", async ({ page, request }) => {
  const s = w().scenarios.execution;
  const job = s.job!;
  const { dispatcher, technician, technician_peer: peer } = w().users;

  // Assign.
  await openAs(page, dispatcher, `/jobs/${job}`);
  await expect(page.getByText(s.job_code!).first()).toBeVisible();
  await expect(page.getByRole("button", { name: "Close Job" })).toBeDisabled();
  await expect(page.getByRole("button", { name: "Start work" })).toHaveCount(0);
  await fromDetail(page, "Assign responsibility");
  await dialog(page).getByRole("combobox", { name: "Responsible employee" }).click();
  await page.getByPlaceholder("Type at least 2 name characters…").fill(technician.name);
  await page.getByRole("option", { name: new RegExp(`^${technician.name} · ${technician.id}$`) }).click();
  await expect(submit(page, "Assign responsibility")).toBeDisabled();
  await confirmBox(page).check();
  await submit(page, "Assign responsibility").click();
  await expect(dialog(page)).toHaveCount(0);
  expect(await jobData(request, dispatcher, job)).toMatchObject({ state: "RELEASED", assignment: { member_id: technician.id } });

  // Start: a colleague with the very same duty is refused and nothing changes.
  await openOperation(page, peer, job, "START");
  await confirmBox(page).check();
  await submit(page, "Start work").click();
  await expect(dialog(page).getByRole("alert")).toContainText("Only the currently assigned employee can start this Job.");
  expect((await jobData(request, dispatcher, job)).state).toBe("RELEASED");

  // The assigned employee starts, without any general Jobs read.
  const sent = recordApi(page);
  await openOperation(page, technician, job, "START");
  await expect(dialog(page).getByText(s.job_code!, { exact: true })).toBeVisible();
  await confirmBox(page).check();
  await submit(page, "Start work").click();
  await expect(page.getByRole("status").filter({ hasText: "Start work: recorded successfully." })).toBeVisible();
  expect((await jobData(request, dispatcher, job)).state).toBe("ACTIVE");
  expect(sent.requests().filter((r) => r === "GET /jobs" || r === `GET /jobs/${job}`)).toEqual([]);

  // Hold.
  await openAs(page, dispatcher, `/jobs/${job}`);
  await fromDetail(page, "Place on hold");
  await dialog(page).getByLabel("Reason").fill("Waiting for site access.");
  await confirmBox(page).check();
  await submit(page, "Place on hold").click();
  await expect(dialog(page)).toHaveCount(0);
  await expect(page.getByText("Waiting for site access.").first()).toBeVisible();

  // While held, completion is refused and assessment says why closeout is blocked.
  await openOperation(page, technician, job, "COMPLETE");
  await dialog(page).getByLabel("Whole-deliverable completion statement").fill("Done.");
  await confirmBox(page).check();
  await submit(page, "Complete deliverable").click();
  await expect(dialog(page).getByRole("alert")).toContainText("Resolve every open hold");
  expect(await jobData(request, dispatcher, job)).toMatchObject({ state: "ACTIVE", has_open_hold: true });

  await openAs(page, dispatcher, `/jobs/${job}`);
  await fromDetail(page, "Assess closeout readiness");
  await confirmBox(page).check();
  await submit(page, "Assess closeout readiness").click();
  const assessment = dialog(page).getByRole("region", { name: "Closeout assessment" });
  await expect(assessment).toContainText("BLOCKED");
  await expect(assessment).toContainText("Complete the agreed deliverable before closeout.");
  await expect(assessment).toContainText("Resolve every open hold, then assess again.");
  await submit(page, "Cancel").click();

  // Resolve the hold.
  await fromDetail(page, "Resolve a hold");
  const holds = dialog(page).getByLabel("Open hold");
  await holds.selectOption((await holds.locator("option", { hasText: "Waiting for site access." }).getAttribute("value"))!);
  await dialog(page).getByLabel("Reason").fill("Access granted.");
  await confirmBox(page).check();
  await submit(page, "Resolve a hold").click();
  await expect(dialog(page)).toHaveCount(0);
  await expect(page.getByText("No open holds.")).toBeVisible();
  expect(await jobData(request, dispatcher, job)).toMatchObject({ state: "ACTIVE", has_open_hold: false });

  // Complete: the agreed work is shown, and both a statement and the explicit confirmation are required.
  await openOperation(page, technician, job, "COMPLETE");
  await expect(dialog(page).getByText("Agreed deliverable")).toBeVisible();
  await expect(dialog(page).getByText("Agreed completion conditions")).toBeVisible();
  await confirmBox(page).check();
  await expect(submit(page, "Complete deliverable")).toBeDisabled();
  await dialog(page).getByLabel("Whole-deliverable completion statement").fill("The whole agreed deliverable is complete.");
  await confirmBox(page).check();
  await submit(page, "Complete deliverable").click();
  await expect(page.getByRole("status").filter({ hasText: "Complete deliverable: recorded successfully." })).toBeVisible();
  expect((await jobData(request, dispatcher, job)).state).toBe("COMPLETED");

  // Close: not before a current READY assessment.
  await openAs(page, dispatcher, `/jobs/${job}`);
  await fromDetail(page, "Close Job");
  await expect(submit(page, "Close Job")).toBeDisabled();
  await expect(confirmBox(page)).toHaveCount(0);
  await dialog(page).locator("#job-assessment-confirm").check();
  await submit(page, "Assess closeout readiness").click();
  await expect(assessment).toContainText("READY");
  expect((await jobData(request, dispatcher, job)).state).toBe("COMPLETED");
  await dialog(page).getByLabel("Closeout statement (optional)").fill("Closed after review.");
  await confirmBox(page).check();
  await submit(page, "Close Job").click();
  await expect(dialog(page)).toHaveCount(0);
  await expect(page.getByText("Closed after review.").first()).toBeVisible();
  expect((await jobData(request, dispatcher, job)).state).toBe("CLOSED");
  for (const label of ["Assign responsibility", "Place on hold", "Resolve a hold", "Assess closeout readiness", "Close Job"])
    await expect(page.getByRole("button", { name: label, exact: true })).toBeDisabled();
  const timeline = page.getByRole("list", { name: "Job timeline" });
  for (const entry of ["Released", "Responsibility assigned", "Started", "Hold placed", "Hold resolved", "Completed", "Closed"])
    await expect(timeline.getByText(entry, { exact: true })).toHaveCount(1);
});

test("refusals: start before assignment, a stale review, a missing duty and another company", async ({ page, request }) => {
  const s = w().scenarios.refusals;
  const job = s.job!;
  const { dispatcher, technician, foreign_dispatcher: foreign, officer } = w().users;

  await openOperation(page, technician, job, "START");
  await expect(dialog(page).getByText("Assign responsibility before starting work.")).toBeVisible();
  await expect(submit(page, "Start work")).toBeDisabled();

  // The Job changes after the review: the old confirmation is refused, nothing is recorded, and a fresh confirmation is required.
  await openAs(page, dispatcher, `/jobs/${job}`);
  await fromDetail(page, "Place on hold");
  await dialog(page).getByLabel("Reason").fill("Stale hold.");
  await confirmBox(page).check();
  const elsewhere = await api(request, dispatcher, "POST", `/jobs/${job}/holds`, {
    expected_generation: await generation(request, dispatcher, job, "HOLD"), request_key: "elsewhere-hold", command_identity: "6f1c2b7e-2d4a-4a57-9a53-1f0f6f3b9c11", reason: "Placed elsewhere.",
  });
  expect(elsewhere.status).toBe(200);
  await submit(page, "Place on hold").click();
  await expect(dialog(page).getByRole("alert")).toContainText("Review the refreshed Job context");
  await expect(confirmBox(page)).not.toBeChecked();
  await expect(submit(page, "Place on hold")).toBeDisabled();
  expect((await jobData(request, dispatcher, job)).open_holds.map((h) => h.reason)).toEqual(["Placed elsewhere."]);

  // A viewer without Jobs duties is offered nothing, and the server agrees.
  await openAs(page, officer, `/jobs/${job}`);
  await expect(page.getByText("Placed elsewhere.").first()).toBeVisible();
  await expect(page.getByLabel("Job operations")).toHaveCount(0);
  expect((await api(request, officer, "GET", `/jobs/${job}/operation-context?operation=HOLD`)).status).toBe(403);

  // The same duties in another company reach nothing.
  expect((await api(request, foreign, "GET", `/jobs/${job}`)).status).toBe(404);
  expect((await api(request, foreign, "GET", `/jobs/${job}/operation-context?operation=ASSIGN`)).status).toBe(404);
  await openOperation(page, foreign, job, "ASSIGN");
  await expect(dialog(page).getByRole("alert")).toContainText("unavailable with your current access");
  await expect(dialog(page).getByText(s.job_code!)).toHaveCount(0);
});

test("the execution screens stay accessible and phone-safe against real data", async ({ page }) => {
  const job = w().scenarios.refusals.job!;
  await openAs(page, w().users.dispatcher, `/jobs/${job}`, 320);
  for (const open of [false, true]) {
    if (open) await fromDetail(page, "Place on hold");
    else await expect(page.getByRole("button", { name: "Place on hold" })).toBeVisible();
    await page.evaluate(() => Promise.all(document.getAnimations().filter((a) => a.effect?.getComputedTiming().iterations !== Infinity).map((a) => a.finished.catch(() => undefined))));
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    const results = await new AxeBuilder({ page }).analyze();
    expect(results.violations.map((v) => `${v.id}: ${v.help}`)).toEqual([]);
  }
});
