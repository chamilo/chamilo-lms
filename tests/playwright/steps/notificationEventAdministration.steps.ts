import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then, After } = createBdd()
const endpoint = "/admin/notification-event-data"
const context = "?cid=0&sid=0&gid=0"
const state = new WeakMap<Page, { id: number; title: string }>()

function actions(page: Page, id: number) {
  return page.getByTestId(`notification-event-actions-${id}`)
}

When("I create a notification event for this scenario", async ({ page }) => {
  await expect(page.getByTestId("notification-event-list")).toBeVisible()
  await expect(page.locator(".app-breadcrumb a[href='/admin/platform']")).toBeVisible()
  await page.getByTestId("notification-event-add").locator("a").click()
  const form = page.getByTestId("notification-event-form")
  await expect(form).toBeVisible()
  await page.locator("#notification-event-type").click()
  // Account expiration is the first of the two fixed event types, regardless of UI language.
  await page.getByRole("option").first().click()
  const title = `QA08B-${Date.now()}`
  await form.locator("[name='title']").fill(title)
  await form.locator("[name='content']").fill("Account reminder")
  await form.locator("[name='link']").fill("/main/auth/profile.php")
  await form.locator("#notification-event-days").fill("7")
  const responsePromise = page.waitForResponse(
    (response) => new URL(response.url()).pathname === `${endpoint}/0` && response.request().method() === "POST",
  )
  await form.locator("button[type='submit']").click()
  const response = await responsePromise
  expect(response.status()).toBe(201)
  const data = await response.json()
  state.set(page, { id: data.id, title })
  expect(data.eventType).toBe("1")
  expect(data.dayDiff).toBe(7)
  await expect(page.getByTestId("notification-event-list")).toBeVisible()
  await page.locator("#notification-event-filter").fill(title)
  await expect(actions(page, data.id)).toBeVisible()
})

Then("I can edit the notification event without changing its type", async ({ page }) => {
  const record = state.get(page)
  if (!record) throw new Error("No notification event was created.")
  await actions(page, record.id).getByTestId("notification-event-edit").locator("a").click()
  const form = page.getByTestId("notification-event-form")
  await expect(form.locator("[name='title']")).toHaveValue(record.title)
  await expect(page.locator("#notification-event-type")).toBeDisabled()
  record.title += "-edited"
  await form.locator("[name='title']").fill(record.title)
  await form.locator("#notification-event-persistent").check()
  const responsePromise = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === `${endpoint}/${record.id}` && response.request().method() === "POST",
  )
  await form.locator("button[type='submit']").click()
  const response = await responsePromise
  expect(response.ok()).toBeTruthy()
  const data = await response.json()
  expect(data.eventType).toBe("1")
  expect(data.persistent).toBe(true)
  await expect(page.getByTestId("notification-event-list")).toBeVisible()
  await page.locator("#notification-event-filter").fill(record.title)
  await expect(actions(page, record.id)).toBeVisible()
})

Then("I can delete the notification event from the Vue list", async ({ page }) => {
  const record = state.get(page)
  if (!record) throw new Error("No notification event was created.")
  await actions(page, record.id).getByTestId("notification-event-delete").click()
  const responsePromise = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === `${endpoint}/${record.id}/delete` && response.request().method() === "POST",
  )
  await page.locator(".p-confirmdialog-accept-button").click()
  const response = await responsePromise
  expect(response.ok()).toBeTruthy()
  await expect(actions(page, record.id)).toHaveCount(0)
  state.delete(page)
})

When("I select the justification expiration event type", async ({ page }) => {
  await expect(page.getByTestId("notification-event-form")).toBeVisible()
  await page.locator("#notification-event-type").click()
  await page.getByRole("option").nth(1).click()
})

When("I select the account expiration event type", async ({ page }) => {
  await page.locator("#notification-event-type").click()
  await page.getByRole("option").first().click()
})

After({ tags: "@lot08b" }, async ({ page }) => {
  const record = state.get(page)
  if (!record) return
  const origin = new URL(page.url()).origin
  const response = await page.request.post(`${origin}${endpoint}/${record.id}/delete${context}`, {
    data: {},
    headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
  })
  if (!response.ok() && response.status() !== 404) throw new Error(`Notification cleanup failed: ${response.status()}`)
  state.delete(page)
})
