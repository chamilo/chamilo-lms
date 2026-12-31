import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()

// Steps for the session forms (SessionAdd.vue, also rendered by SessionEdit.vue) and for the two pages that follow
// the creation of a session (SessionEnrollmentStep.vue).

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

When("I choose {string} in the session enrollment list", async ({ page }, text: string) => {
  const search = page.locator("#session-enrollment-search")
  await expect(search).toBeEnabled()
  await search.fill(text)
  await page.locator('button[name="session_enrollment_search"]').click()
  const available = page.getByTestId("session-enrollment-available")
  // The code of the course, or the username, is in brackets: "TEMP" must not choose "TEMP_PRIVATE (TEMPPRIVATE)".
  const exact = available.getByRole("checkbox", { name: `(${text})` })
  const option = exact.or(available.getByRole("checkbox", { name: text })).first()
  await expect(option).toBeVisible()
  await ((await exact.count()) > 0 ? exact.first() : option).check()
  await expect(page.getByTestId("session-enrollment-selected")).toContainText(text, { ignoreCase: true })
})

// The date fields of the session form have a time, and then BaseCalendar does not let anyone type in them. The time
// stays as it is.
When("I set the session date {string} to {string}", async ({ page }, field: string, date: string) => {
  const [year, month, day] = date.split("-").map(Number)
  const input = page.locator(`#${field}`)
  // The calendar opens above the field when there is no room below it, and then part of it is out of the window.
  await input.evaluate((element: HTMLElement) => {
    element.style.scrollMarginTop = "150px"
    element.scrollIntoView({ block: "start" })
  })
  await input.click()
  const panel = page.locator(".p-datepicker-panel")
  await expect(panel).toHaveCount(1)
  await panel.locator(".p-datepicker-select-year").click()
  const firstYear = async () => Number.parseInt(await panel.locator(".p-datepicker-year").first().innerText(), 10)
  while ((await firstYear()) > year) {
    await panel.locator(".p-datepicker-prev-button").click()
  }
  while ((await firstYear()) + 9 < year) {
    await panel.locator(".p-datepicker-next-button").click()
  }
  // PrimeVue repeats the text of the chosen year in a hidden element, so the text is not exactly the year.
  await panel
    .locator(".p-datepicker-year")
    .filter({ hasText: String(year) })
    .click()
  await panel
    .locator(".p-datepicker-month")
    .nth(month - 1)
    .click()
  await panel.locator(`.p-datepicker-day-cell:not(.p-datepicker-other-month)[aria-label="${day}"]`).click()
  await panel.locator(".base-calendar-footer button").last().click()
  await expect(panel).toHaveCount(0)
  await expect(input).toHaveValue(new RegExp(String(year)))
})
