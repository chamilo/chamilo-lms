import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then, After } = createBdd()
const endpoint = "/admin/contact-category-data"
const context = "?cid=0&sid=0&gid=0"
const state = new WeakMap<Page, { id: number; title: string }>()

function actions(page: Page, id: number) {
  return page.getByTestId(`contact-category-actions-${id}`)
}

function waitForPost(page: Page, path: string) {
  return page.waitForResponse(
    (response) => new URL(response.url()).pathname === path && response.request().method() === "POST",
  )
}

When("I create a temporary contact category", async ({ page }) => {
  await expect(page.getByTestId("contact-category-list")).toBeVisible()
  await expect(page.locator(".app-breadcrumb a[href='/admin/platform']")).toBeVisible()
  await page.getByTestId("contact-category-add").locator("a").click()
  const form = page.getByTestId("contact-category-form")
  const title = `QA08D-contact-${Date.now()}`
  await form.locator("[name='title']").fill(title)
  await form.locator("[name='email']").fill("qa08d@example.test")
  const pending = waitForPost(page, `${endpoint}/0`)
  await form.locator("button[type='submit']").click()
  const response = await pending
  expect(response.status()).toBe(201)
  const data = await response.json()
  state.set(page, { id: data.id, title })
  await expect(page.getByTestId("contact-category-list")).toBeVisible()
  await page.locator("#contact-category-search").fill(title)
  await expect(actions(page, data.id)).toBeVisible()
})

Then("I can edit the temporary contact category and reject an invalid email", async ({ page }) => {
  const record = state.get(page)
  if (!record) throw new Error("No temporary category was created.")
  await actions(page, record.id).getByTestId("contact-category-edit").locator("a").click()
  const form = page.getByTestId("contact-category-form")
  await expect(form.locator("[name='title']")).toHaveValue(record.title)
  await form.locator("[name='email']").fill("not-an-email")
  const invalid = waitForPost(page, `${endpoint}/${record.id}`)
  await form.locator("button[type='submit']").click()
  expect((await invalid).status()).toBe(422)
  record.title += "-edited"
  await form.locator("[name='title']").fill(record.title)
  await form.locator("[name='email']").fill("qa08d-edited@example.test")
  const pending = waitForPost(page, `${endpoint}/${record.id}`)
  await form.locator("button[type='submit']").click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect((await response.json()).email).toBe("qa08d-edited@example.test")
  await expect(page.getByTestId("contact-category-list")).toBeVisible()
})

Then("I can open its old detail URL", async ({ page }) => {
  const record = state.get(page)
  if (!record) throw new Error("No temporary category was created.")
  await page.goto(`/contact/category/${record.id}`)
  await expect(page).toHaveURL(new RegExp(`/admin/contact-categories/${record.id}$`))
  await expect(page.locator("#contact-category-title")).toHaveValue(record.title)
  await expect(page.locator("#contact-category-email")).toBeDisabled()
})

Then("I can delete the temporary contact category", async ({ page }) => {
  const record = state.get(page)
  if (!record) throw new Error("No temporary category was created.")
  await page.goto("/admin/contact-categories")
  await expect(page.getByTestId("contact-category-list")).toBeVisible()
  await page.locator("#contact-category-search").fill(record.title)
  await actions(page, record.id).getByTestId("contact-category-delete").click()
  const pending = waitForPost(page, `${endpoint}/${record.id}/delete`)
  await page.locator(".p-confirmdialog-accept-button").click()
  expect((await pending).status()).toBe(200)
  await expect(actions(page, record.id)).toHaveCount(0)
  state.delete(page)
})

Then("the contact category administration data is forbidden", async ({ page }) => {
  const origin = new URL(page.url()).origin
  const response = await page.request.get(`${origin}${endpoint}${context}`, { headers: { Accept: "application/json" } })
  expect(response.status()).toBe(403)
})

After({ tags: "@lot08d-contact" }, async ({ page }) => {
  const record = state.get(page)
  if (!record) return
  const origin = new URL(page.url()).origin
  const response = await page.request.post(`${origin}${endpoint}/${record.id}/delete${context}`, {
    data: {},
    headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
  })
  if (!response.ok() && response.status() !== 404)
    throw new Error(`Contact category cleanup failed: ${response.status()}`)
  state.delete(page)
})
