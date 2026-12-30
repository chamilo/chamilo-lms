import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()
const profiles = "/admin/skill-levels/profiles"
const levels = "/admin/skill-levels/levels"

async function save(page: Page, kind: string) {
  const response = page.waitForResponse(
    (res) =>
      res.request().method() === "POST" && new URL(res.url()).pathname.startsWith(`/admin/skill-level-data/${kind}/`),
  )
  await page.getByTestId("skill-level-save").click()
  expect((await response).ok()).toBeTruthy()
  await expect(page.getByTestId("skill-level-list")).toBeVisible()
}

function row(page: Page, title: string) {
  return page.getByRole("row").filter({ has: page.getByText(title, { exact: true }) })
}

async function remove(page: Page, title: string) {
  await row(page, title).getByTestId("skill-level-delete").click()
  const response = page.waitForResponse(
    (res) => res.request().method() === "POST" && new URL(res.url()).pathname.endsWith("/delete"),
  )
  await page.locator(".p-confirmdialog-accept-button").click()
  expect((await response).ok()).toBeTruthy()
  await expect(row(page, title)).toHaveCount(0)
}

When("I manage a temporary skill level profile and its levels", async ({ page }) => {
  const profile = `QA09A1-${Date.now()}`
  const renamed = `${profile}-edited`
  const first = `${profile}-first`
  const second = `${profile}-second`
  await page.goto(`${profiles}/create`)
  await page.locator("input[name='title']").fill(profile)
  await save(page, "profiles")
  await page.locator("input[name='q']").fill(profile)
  await row(page, profile).locator("a[href$='/edit']").click()
  await page.locator("input[name='title']").fill(renamed)
  await save(page, "profiles")
  for (const [title, shortTitle] of [
    [first, "FIRST"],
    [second, "SECOND"],
  ]) {
    await page.goto(`${levels}/create`)
    await page.locator("input[name='title']").fill(title)
    await page.locator("input[name='shortTitle']").fill(shortTitle)
    await page.locator("#skill-level-profile").click()
    await page.getByRole("option", { name: renamed, exact: true }).click()
    await save(page, "levels")
  }
  await page.goto(profiles)
  await page.locator("input[name='q']").fill(renamed)
  const profileRow = row(page, renamed)
  await expect(profileRow.getByText(first, { exact: true })).toBeVisible()
  const secondLevel = profileRow.locator("[data-testid^='profile-level-']").filter({ hasText: second })
  const moved = page.waitForResponse(
    (res) => res.request().method() === "POST" && new URL(res.url()).pathname.endsWith("/move"),
  )
  await secondLevel.getByTestId("skill-level-up").click()
  expect((await moved).ok()).toBeTruthy()
  await expect(profileRow.locator("[data-testid^='profile-level-']").first()).toContainText(second)
  await page.goto(levels)
  await page.locator("input[name='q']").fill(profile)
  await remove(page, first)
  await remove(page, second)
  await page.goto(profiles)
  await page.locator("input[name='q']").fill(renamed)
  await remove(page, renamed)
})
