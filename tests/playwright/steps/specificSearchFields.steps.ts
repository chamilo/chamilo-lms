import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can manage a specific search field in Vue", async ({ page }) => {
  const endpoint = "/admin/specific-search-field-data"
  const title = `QA${Date.now()}`
  await expect(page).toHaveURL(/\/admin\/specific-search-fields(?:[?#]|$)/)
  await expect(page.locator(".app-breadcrumb a[href$='/admin/system']")).toBeVisible()
  await page.getByTestId("specific-search-field-add").getByRole("link").click()
  const form = page.getByTestId("specific-search-field-form")
  await form.locator("[name=title]").fill(title)
  const createdResponse = page.waitForResponse(
    (response) => new URL(response.url()).pathname === `${endpoint}/0` && response.request().method() === "POST",
  )
  await form.locator("button[type=submit]").click()
  const created = await createdResponse
  expect(created.status()).toBe(201)
  const field = await created.json()
  const actions = page.getByTestId(`specific-search-field-actions-${field.id}`)
  await page.locator("[name=q]").fill(title)
  await actions.getByRole("link").click()
  await expect(page.locator("#specific-search-field-code")).toHaveValue(field.code)
  const renamed = `R${Date.now()}`
  await form.locator("[name=title]").fill(renamed)
  const updatedResponse = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === `${endpoint}/${field.id}` && response.request().method() === "POST",
  )
  await form.locator("button[type=submit]").click()
  const updated = await updatedResponse
  expect(updated.status()).toBe(200)
  expect((await updated.json()).code).toBe(field.code)
  await page.locator("[name=q]").fill(renamed)
  await actions.getByTestId("specific-search-field-delete").click()
  const deletedResponse = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === `${endpoint}/${field.id}/delete` && response.request().method() === "POST",
  )
  await page.locator(".p-confirmdialog-accept-button").click()
  expect((await deletedResponse).status()).toBe(200)
  await expect(actions).toHaveCount(0)
})
