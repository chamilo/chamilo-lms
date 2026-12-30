import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can review the session course copy controls without copying resources", async ({ page }) => {
  await expect(page).toHaveURL(/\/admin\/session-course-copy$/)
  await expect(page.locator("#origin_session")).toBeVisible()
  await expect(page.locator("#destination_session")).toBeVisible()
  await expect(page.locator('input#copy_type-0[name="copy_type"]')).toBeChecked()
  await expect(page.locator('input#copy_type-1[name="copy_type"]')).toBeEnabled()
  await expect(page.locator("#copy_only_session_items")).not.toBeChecked()
  await page.locator('input#copy_type-1[name="copy_type"]').check()
  await expect(page.locator('input#copy_type-1[name="copy_type"]')).toBeChecked()
})
