import { expect, Page, Request } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then } = createBdd()
const records = new WeakMap<Page, { requests: { url: URL; navigation: boolean }[]; listener: (request: Request) => void }>()

const exerciseFrame = (page: Page) => page.frameLocator("iframe.lp-runtime-iframe")
// The buttons' MDI icon is part of their accessible name, so match their text instead.
const startButton = (page: Page) =>
  exerciseFrame(page)
    .locator("button")
    .filter({ hasText: /^\s*(Start test|Proceed with the test)\s*$/ })
    .first()

When("I record embedded exercise startup requests", async ({ page }) => {
  const requests: { url: URL; navigation: boolean }[] = []
  const listener = (request: Request) => {
    try {
      const url = new URL(request.url())
      const navigation = request.isNavigationRequest()
      // The initial document request can precede Playwright attaching its frame.
      if (navigation && url.searchParams.get("lp_init") === "1" && url.searchParams.get("embedded") === "1") {
        requests.push({ url, navigation })
      } else if (request.frame().parentFrame() === page.mainFrame()) {
        requests.push({ url, navigation })
      }
    } catch {
      // Service worker requests do not have a frame.
    }
  }
  records.set(page, { requests, listener })
  page.on("request", listener)
})

Then("the embedded exercise should start with a single recorded item view and session check", async ({ page }) => {
  const record = records.get(page)
  if (!record) throw new Error("Missing embedded exercise startup recording.")

  try {
    await expect(startButton(page)).toBeVisible({ timeout: 30_000 })
    await expect.poll(() => record.requests.filter(({ url }) => url.pathname === "/session/expiration").length).toBe(1)
    const overviewRequests = record.requests.filter(
      ({ url, navigation }) => navigation && /^\/resources\/exercise\/\d+\/\d+\/overview$/.test(url.pathname),
    )
    expect(overviewRequests).toHaveLength(1)
    expect(Number(overviewRequests[0].url.searchParams.get("learnpath_item_view_id"))).toBeGreaterThan(0)
    expect(record.requests.filter(({ url }) => url.pathname === "/check-session")).toHaveLength(1)
    expect(record.requests.filter(({ url }) => url.pathname === "/course-context-roles")).toHaveLength(0)
    // The platform settings and session monitor must still be loaded normally.
    expect(record.requests.filter(({ url }) => url.pathname === "/platform-config/list")).toHaveLength(1)
    expect(record.requests.filter(({ url }) => url.pathname === "/session/expiration")).toHaveLength(1)
    // A normal learner in this same-context fixture must reuse the parent's data.
    expect(record.requests.filter(({ url }) => url.pathname === "/platform-config/list/course_settings")).toHaveLength(0)
    expect(record.requests.filter(({ url }) => /^\/api\/courses\/\d+$/.test(url.pathname))).toHaveLength(0)
    console.log("[LP exercise startup]", record.requests.map(({ url }) => url.pathname))
  } finally {
    page.off("request", record.listener)
    records.delete(page)
  }
})

When("I start the exercise inside the learning path frame", async ({ page }) => {
  await startButton(page).click()
})

When("I answer {string} with {string} inside the frame", async ({ page }, question: string, answer: string) => {
  const frame = exerciseFrame(page)
  await expect(frame.getByText(question, { exact: true }).first()).toBeVisible({ timeout: 30_000 })
  // The answer field is a TinyMCE editor: its textarea is hidden, and only an editor event updates the v-model.
  const field = frame.locator("textarea[id^='question_'][id$='_text']").first()
  await expect
    .poll(() => field.evaluate((element) => Boolean((window as any).tinymce?.get(element.id)?.initialized)), {
      timeout: 20_000,
    })
    .toBe(true)
  await field.evaluate((element, value) => {
    const editor = (window as any).tinymce.get(element.id)
    editor.setContent(value)
    editor.fire("change")
  }, answer)
})

When("I finish the exercise inside the learning path frame", async ({ page }) => {
  await exerciseFrame(page)
    .locator("button")
    .filter({ hasText: /^\s*Finish test\s*$/ })
    .click()
})

Then("the learning path frame should show {string}", async ({ page }, message: string) => {
  await expect(exerciseFrame(page).getByText(message).first()).toBeVisible({ timeout: 30_000 })
})
