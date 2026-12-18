import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can open the session creation form without creating a session", async ({ page }) => {
  await page.locator('a[href="/admin/session-add"]').first().click()
  await expect(page).toHaveURL(/\/admin\/session-add(?:\?.*)?$/)
  await expect(page.locator("#title")).toBeVisible()
  const submit = page.locator('button[name="session_add_submit"]')
  await expect(submit).toBeDisabled()
  await page.locator("#title").fill("QA session preview only")
  await expect(submit).toBeEnabled()
  if (!(await page.locator("#access-1").isVisible())) {
    await page.locator("#session-add-advanced button").first().click()
  }
  const accessStart = page.locator("#access_start_date")
  const displayStart = page.locator("#display_start_date")
  await expect(accessStart).toBeVisible()
  await expect(accessStart).toHaveAttribute("type", "text")
  await expect(displayStart).toHaveAttribute("type", "text")
  await expect(accessStart).not.toHaveValue("")
  const originalDisplayStart = await displayStart.inputValue()
  await page.locator("#clear_access_start_date").click()
  await expect(accessStart).toHaveValue("")
  await expect(page.locator("#clear_access_start_date")).toBeDisabled()
  await expect(displayStart).toHaveValue(originalDisplayStart)
  await page.locator('label[for="access-1"]').click()
  await expect(page.locator("#duration")).toBeVisible()
  await expect(accessStart).toHaveCount(0)
  await page.locator('label[for="access-0"]').click()
  await expect(accessStart).toBeVisible()
  await expect(accessStart).toHaveValue("")
  await expect(displayStart).toHaveValue(originalDisplayStart)
})

Then("the administrative session creation endpoint denies access", async ({ page }) => {
  const status = await page.evaluate(async () => {
    const response = await fetch("/admin/session-add-data?cid=0&sid=0&gid=0", {
      headers: { Accept: "application/json" },
    })
    return response.status
  })
  expect(status).toBe(403)
})
