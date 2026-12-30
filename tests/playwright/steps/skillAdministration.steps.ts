import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()
const list = "/admin/skill-definitions"
const endpoint = "/admin/skill-definition-data"

function actions(page: Page, id: number) {
  return page.getByTestId(`skill-definition-actions-${id}`)
}

async function save(page: Page, id: number) {
  const response = page.waitForResponse(
    (res) => res.request().method() === "POST" && new URL(res.url()).pathname === `${endpoint}/${id}`,
  )
  await page.getByTestId("skill-definition-save").click()
  const result = await response
  expect(result.ok()).toBeTruthy()
  const data = await result.json()
  await expect(page.getByTestId("skill-definition-list")).toBeVisible()
  return Number(data.id)
}

async function toggle(page: Page, id: number, enabled: boolean) {
  await actions(page, id).getByTestId("skill-definition-status").click()
  const response = page.waitForResponse(
    (res) => res.request().method() === "POST" && new URL(res.url()).pathname === `${endpoint}/${id}/status`,
  )
  await page.locator(".p-confirmdialog-accept-button").click()
  expect((await response).ok()).toBeTruthy()
  await expect(
    actions(page, id)
      .locator("xpath=ancestor::tr")
      .locator(`[data-status='${enabled ? 1 : 0}']`),
  ).toBeVisible()
}

When("I manage temporary skill definitions", async ({ page }) => {
  const prefix = `QA09A2-${Date.now()}`
  await page.goto(`${list}/create`)
  await expect(
    page.getByTestId("skill-definition-form"),
    "Use a test database with supported skill extra fields",
  ).toBeVisible()
  await page.locator("input[name='title']").fill(`${prefix}-parent`)
  await page.locator("input[name='shortCode']").fill(`${prefix}-P`)
  const parent = await save(page, 0)
  await page.locator("input[name='q']").fill(prefix)
  await actions(page, parent).getByRole("link", { name: "Create child skill" }).click()
  await page.locator("input[name='title']").fill(`${prefix}-child`)
  await page.locator("input[name='shortCode']").fill(`${prefix}-C`)
  const child = await save(page, 0)
  await page.locator("input[name='q']").fill(prefix)
  await actions(page, parent).getByRole("link", { name: "Edit", exact: true }).click()
  await page.locator("input[name='title']").fill(`${prefix}-renamed`)
  await save(page, parent)
  await page.locator("input[name='q']").fill(prefix)
  await expect(actions(page, child).locator("xpath=ancestor::tr")).toContainText(`${prefix}-renamed`)
  await toggle(page, parent, false)
  await expect(actions(page, child).locator("xpath=ancestor::tr").locator("[data-status='0']")).toBeVisible()
  await toggle(page, parent, true)
  await expect(actions(page, child).locator("xpath=ancestor::tr").locator("[data-status='0']")).toBeVisible()
  // Physical deletion is intentionally unavailable. Leave only disabled QA definitions.
  await toggle(page, parent, false)
})
