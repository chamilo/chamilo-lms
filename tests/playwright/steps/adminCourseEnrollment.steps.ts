import { expect, Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then } = createBdd()
const endpoint = "/admin/course-enrollment-data?cid=0&sid=0&gid=0"

async function selectEnrollmentOption(page: Page, label: string, picker: string) {
  const list = page.locator(`#${picker}`)
  const search = list.locator("input").first()
  await search.fill(label)
  const option = list.getByRole("option", { name: label, exact: true })
  await expect(option).toBeVisible()
  if ((await option.getAttribute("aria-selected")) !== "true") {
    await option.click()
  }
  await expect(option).toHaveAttribute("aria-selected", "true")
  await search.fill("")
}

When("I select {string} in the enrollment picker {string}", async ({ page }, label: string, picker: string) => {
  // The legacy filler scenario must work even on platforms with >1000 users.
  if (picker === "enrollment-users") {
    await page.locator("#enrollment-user-letter").click()
    await page.getByRole("option", { name: "W", exact: true }).click()
    const [response] = await Promise.all([
      page.waitForResponse(
        (response) => response.url().includes("/admin/course-enrollment-data") && response.request().method() === "GET",
      ),
      page
        .locator("form")
        .filter({ has: page.locator("#enrollment-user-letter") })
        .locator('button[type="submit"]')
        .click(),
    ])
    expect(response.ok()).toBe(true)
  }
  await selectEnrollmentOption(page, label, picker)
})

Then("I can open the modern course enrollment picker", async ({ page }) => {
  await page.locator('a[href="/admin/course-enrollment"]').first().click()
  await expect(page).toHaveURL(/\/admin\/course-enrollment(?:\?|$)/)
  const response = await page.request.get(`${endpoint}&userLetter=&courseLetter=`)
  expect(response.ok()).toBe(true)
  const data = await response.json()
  expect(data.users.length).toBeGreaterThan(0)
  expect(data.courses.length).toBeGreaterThan(0)
  const button = page.locator('button[name="enroll_users"]')
  await expect(button).toBeDisabled()
  // Both lists must remain visible without opening a dropdown.
  const userList = page.locator("#enrollment-users")
  const courseList = page.locator("#enrollment-courses")
  await expect(userList.getByRole("listbox")).toBeVisible()
  await expect(courseList.getByRole("listbox")).toBeVisible()

  // Load all options explicitly; the default user letter may restrict the initial list.
  for (const selector of ["#enrollment-user-letter", "#enrollment-course-letter"]) {
    const dropdown = page.locator(selector)
    await dropdown.click()
    await expect(dropdown).toHaveAttribute("aria-expanded", "true")
    await expect(dropdown).toHaveAttribute("aria-controls", /.+/)
    const popupId = await dropdown.getAttribute("aria-controls")
    // The first option represents all records in every locale.
    await page.locator(`[id="${popupId}"]`).getByRole("option").first().click()
  }
  const [allResponse] = await Promise.all([
    page.waitForResponse(
      (response) => response.url().includes("/admin/course-enrollment-data") && response.request().method() === "GET",
    ),
    page
      .locator("form")
      .filter({ has: page.locator("#enrollment-user-letter") })
      .locator('button[type="submit"]')
      .click(),
  ])
  expect(allResponse.ok()).toBe(true)
  const options = await allResponse.json()
  expect(options.users.length).toBeGreaterThan(0)
  expect(options.courses.length).toBeGreaterThan(0)
  await selectEnrollmentOption(page, options.users[0].label, "enrollment-users")
  await selectEnrollmentOption(page, options.courses[0].label, "enrollment-courses")
  await expect(button).toBeEnabled()

  // Searching for another option must not discard previously selected values.
  if (options.users.length > 1) {
    await selectEnrollmentOption(page, options.users[1].label, "enrollment-users")
    await expect(userList.getByRole("option", { name: options.users[0].label, exact: true })).toHaveAttribute(
      "aria-selected",
      "true",
    )
    await expect(userList.getByRole("option", { name: options.users[1].label, exact: true })).toHaveAttribute(
      "aria-selected",
      "true",
    )
  }
  if (options.courses.length > 1) {
    await selectEnrollmentOption(page, options.courses[1].label, "enrollment-courses")
    await expect(courseList.getByRole("option", { name: options.courses[0].label, exact: true })).toHaveAttribute(
      "aria-selected",
      "true",
    )
  }
  await button.locator("..").locator('button:not([name="enroll_users"])').click()
  await expect(button).toBeDisabled()
  await expect(userList.locator('[role="option"][aria-selected="true"]')).toHaveCount(0)
  await expect(courseList.locator('[role="option"][aria-selected="true"]')).toHaveCount(0)
  await page.goto("/main/admin/subscribe_user2course.php")
  await expect(page).toHaveURL(/\/admin\/course-enrollment(?:\?|$)/)
})

Then("invalid administrative enrollment selections are rejected", async ({ page }) => {
  const options = await page.request.get(`${endpoint}&userLetter=&courseLetter=`)
  expect(options.ok()).toBe(true)
  const { users, courses } = await options.json()
  for (const [userIds, courseCodes, status] of [
    ["[]", JSON.stringify([courses[0].code]), 400],
    ['{"0":1}', JSON.stringify([courses[0].code]), 400],
    ["[2147483647]", JSON.stringify([courses[0].code]), 404],
    [JSON.stringify([users[0].id]), '["QA_NOT_A_REAL_COURSE_04C"]', 404],
  ] as const) {
    const result = await page.request.post(endpoint, {
      form: { userIds, courseCodes },
      headers: { "Sec-Fetch-Site": "same-origin" },
      maxRedirects: 0,
    })
    expect(result.status()).toBe(status)
  }
  const crossSite = await page.request.post(endpoint, {
    form: { userIds: "[]", courseCodes: "[]" },
    // Rejected before authentication: only a JSON caller gets the 403, a page request is redirected.
    headers: { Accept: "application/json", "Sec-Fetch-Site": "cross-site", Origin: "https://other.example.org" },
    maxRedirects: 0,
  })
  expect(crossSite.status()).toBe(403)
})

Then("the administrative enrollment endpoints deny access", async ({ page }) => {
  for (const method of ["GET", "POST"] as const) {
    const result = await page.request.fetch(endpoint, {
      method,
      maxRedirects: 0,
      ...(method === "POST"
        ? { form: { userIds: "[]", courseCodes: "[]" }, headers: { "Sec-Fetch-Site": "same-origin" } }
        : {}),
    })
    expect([302, 303, 401, 403]).toContain(result.status())
  }
})
