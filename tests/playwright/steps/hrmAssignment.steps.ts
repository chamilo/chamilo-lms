import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()

// The HR manager assignment page (HrmAssignments.vue): pick from the available list, then save.
When("I assign the user {string} to the HR manager", async ({ page }, username: string) => {
  await page.locator("#hrm-search").fill(username)
  await page
    .locator("form")
    .filter({ has: page.locator("#hrm-search") })
    .locator('button[type="submit"]')
    .click()
  const row = page
    .locator('[id^="hrm-add-"]')
    .locator("xpath=..")
    .filter({ hasText: `(${username})` })
  await row.locator('[id^="hrm-add-"]').click()
  await page.locator('button[name="hrm_save"]').click()
  const saved = page.waitForResponse(
    (response) => response.request().method() === "POST" && response.url().includes("/admin/hrm-users-data/"),
  )
  await page.getByRole("alertdialog").getByRole("button", { name: "Yes" }).click()
  expect((await saved).ok()).toBeTruthy()
})
