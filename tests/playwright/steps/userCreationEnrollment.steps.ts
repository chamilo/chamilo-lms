import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()
const sameOrigin = { "sec-fetch-site": "same-origin", Accept: "application/json" }
let courseId = 0
let courseLabel = ""
let learnerId = 0

Given("I create an isolated course for new user enrollment", async ({ page }) => {
  const code = `B32ENROL${Date.now()}`
  const created = await page.request.post("/course/create", {
    headers: sameOrigin,
    data: { name: code, code, language: "en_US", fillDemoContent: false },
  })
  expect(created.ok(), await created.text()).toBeTruthy()
  const result = await created.json()
  expect(result.success).toBe(true)
  courseId = Number(result.courseId)
  expect(courseId).toBeGreaterThan(0)

  const options = await page.request.get("/admin/user-add-data", { headers: sameOrigin })
  expect(options.ok(), await options.text()).toBeTruthy()
  const data = await options.json()
  const course = data.courseOptions.find((option: { value: number; label: string }) => option.value === courseId)
  expect(course).toBeTruthy()
  courseLabel = course.label
})

When("I create a learner with that course selected in the add-user form", async ({ page }) => {
  await page.goto("/admin/user-add")
  const field = page.locator("#enrollment_courses")
  await expect(field).toBeVisible()
  const username = `b32learner${Date.now()}`
  await page.locator('input[name="firstname"]').fill("Enrollment")
  await page.locator('input[name="lastname"]').fill("Test")
  await page.locator('input[name="email"]').fill(`${username}@example.com`)
  const usernameField = page.locator('input[name="username"]')
  if (await usernameField.isVisible()) {
    await usernameField.fill(username)
  }
  await page.getByRole("radio", { name: "No", exact: true }).check()
  await field.locator("xpath=ancestor-or-self::*[contains(concat(' ', normalize-space(@class), ' '), ' p-multiselect ')][1]").click({ force: true })
  await page.locator(".p-multiselect-overlay").getByText(courseLabel, { exact: true }).click()
  await page.keyboard.press("Escape")
  const pending = page.waitForResponse((r) => r.url().includes("/admin/user-add-action") && r.request().method() === "POST")
  await page.getByRole("button", { name: "Add", exact: true }).click()
  const response = await pending
  expect(response.ok(), await response.text()).toBeTruthy()
  const result = await response.json()
  expect(result.success).toBe(true)
  expect(result.enrollmentWarning).toBeUndefined()
  learnerId = Number(result.userId)
  expect(learnerId).toBeGreaterThan(0)
})

Then("the newly created learner is directly enrolled in the isolated course", async ({ page }) => {
  const query = new URLSearchParams({ course: `/api/courses/${courseId}`, user: `/api/users/${learnerId}`, status: "5" })
  const response = await page.request.get(`/api/course_rel_users?${query}`, { headers: { Accept: "application/ld+json" } })
  expect(response.ok(), await response.text()).toBeTruthy()
  const data = await response.json()
  const members = data["hydra:member"] ?? data.member ?? []
  expect(members).toHaveLength(1)
})
