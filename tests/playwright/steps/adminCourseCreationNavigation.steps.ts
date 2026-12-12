import { randomBytes } from "node:crypto"
import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then } = createBdd()
const createdCourses = new WeakMap<Page, { title: string; code: string }>()
const headers = { "Sec-Fetch-Site": "same-origin", Accept: "application/json" }

type CourseOption = { value: string | number; label: string }

async function selectCategory(page: Page, label: string) {
  const trigger = page
    .locator("#course_categories")
    .locator("xpath=ancestor-or-self::*[contains(concat(' ', normalize-space(@class), ' '), ' p-multiselect ')][1]")
  await trigger.click()
  const overlay = page.locator(".p-multiselect-overlay:visible")
  const option = overlay.getByRole("option", { name: label, exact: true })
  await expect(option).toHaveCount(1)
  await option.click()
  await page.keyboard.press("Escape")
  await expect(overlay).toHaveCount(0)
}

async function selectLanguage(page: Page, label: string) {
  await page.locator("#course_language").click()
  const overlay = page.locator(".p-select-overlay:visible")
  await overlay.getByRole("option", { name: label, exact: true }).click()
  await expect(overlay).toHaveCount(0)
}

async function submitCourse(page: Page) {
  await expect(page).toHaveURL(/\/admin\/course-add(?:[?#]|$)/)
  const form = page.locator("form").filter({ has: page.locator('input[name="title"]') })
  const [response] = await Promise.all([
    page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname.endsWith("/admin/course-add-action") && response.request().method() === "POST",
    ),
    form.locator('button[type="submit"]').click(),
  ])
  expect(response.status(), "Administrative course creation must succeed before the next step").toBe(201)
  const created = await response.json()
  expect(created.courseId).toBeGreaterThan(0)
  expect(created.code).toBeTruthy()
  await expect(page).toHaveURL(/\/admin\/course-list(?:[?#]|$)/)
  return created as { courseId: number; code: string }
}

async function creationOptions(page: Page) {
  const response = await page.request.get("/admin/course-add-data", { headers })
  expect(response.ok()).toBeTruthy()
  return (await response.json()) as {
    categories: CourseOption[]
    languages: CourseOption[]
    defaultLanguage: string
    hideCode: boolean
    categoryRequired: boolean
  }
}

When("I select administrative course category {string}", async ({ page }, title: string) => {
  const data = await creationOptions(page)
  const matches = data.categories.filter((option) => option.label === title || option.label.startsWith(`${title} (`))
  expect(matches, `Expected one category named ${title}`).toHaveLength(1)
  await selectCategory(page, matches[0].label)
})

When("I select administrative course language {string}", async ({ page }, label: string) => {
  const data = await creationOptions(page)
  if (data.languages.length === 1) {
    expect(data.languages[0].label).toBe(label)
    return
  }
  await selectLanguage(page, label)
})

When("I submit the administrative course creation form", async ({ page }) => {
  await submitCourse(page)
})

When("I create a unique synthetic administrative course", async ({ page }) => {
  const data = await creationOptions(page)
  const title = `QA02A1NAV${randomBytes(4).toString("hex").toUpperCase()}`
  await page.locator('input[name="title"]').fill(title)
  if (!data.hideCode) {
    await page.locator('input[name="visual_code"]').fill(title)
  }
  if (data.categories.length) {
    await selectCategory(page, data.categories[0].label)
  } else {
    expect(data.categoryRequired).toBeFalsy()
  }
  if (data.languages.length > 1) {
    const language = data.languages.find((option) => option.value === data.defaultLanguage)
    expect(language).toBeDefined()
    await selectLanguage(page, language!.label)
  }
  const created = await submitCourse(page)
  if (!data.hideCode) {
    expect(created.code).toBe(title)
  }
  createdCourses.set(page, { title, code: created.code })
})

Then("the new synthetic administrative course is visible in the course list", async ({ page }) => {
  const created = createdCourses.get(page)
  expect(created).toBeDefined()
  await page.goto(`/admin/course-list?keyword=${encodeURIComponent(created!.code)}`)
  await expect(page.getByText(created!.title, { exact: true }).first()).toBeVisible()
})

Then("the administrative course creation link points to Vue", async ({ page }) => {
  await expect(page.locator('a[href="/admin/course-add"]:visible').first()).toBeVisible()
})
