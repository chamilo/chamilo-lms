import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()

// Steps for the session edit form (SessionEdit.vue, which renders SessionAdd.vue).

When("I replace the session tutors with {string}", async ({ page }, username: string) => {
  const input = page.locator("#coach_username")
  await expect(input).toBeVisible()
  const field = page.locator(".field").filter({ has: input })
  const remove = field.locator(".p-chip-remove-icon")
  while ((await remove.count()) > 0) {
    await remove.first().click()
  }
  await input.pressSequentially(username)
  await page.locator(".p-autocomplete-overlay").getByRole("option").filter({ hasText: username }).first().click()
  await expect(field.locator(".p-autocomplete-chip")).toHaveCount(1)
})

When("I select the first multiselect option in {string}", async ({ page }, fieldId: string) => {
  const trigger = page
    .locator(`#${fieldId}`)
    .locator("xpath=ancestor-or-self::*[contains(concat(' ', normalize-space(@class), ' '), ' p-multiselect ')][1]")
  const overlay = page.locator(".p-multiselect-overlay")
  // The overlay of the previous field stays in the DOM while it fades out.
  await expect(overlay).toHaveCount(0)
  await trigger.scrollIntoViewIfNeeded()
  await trigger.click()
  await overlay.getByRole("option").first().click()
  await page.keyboard.press("Escape")
})

When("I add the tag {string} in {string}", async ({ page }, tag: string, fieldId: string) => {
  const input = page.locator(`#${fieldId}`)
  await input.fill(tag)
  // Committed by leaving the field: in the session form, Enter here submitted the whole form.
  await input.blur()
  await expect(input).toHaveValue("")
})

When("I save the session", async ({ page }) => {
  await page.locator("#session-add-submit").click()
  // A successful save leaves the form for the session overview.
  await expect(page.locator("#session-add-submit")).toHaveCount(0)
})
