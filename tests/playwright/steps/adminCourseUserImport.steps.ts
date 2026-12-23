import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()
const endpoint = "/admin/course-user-import-data?cid=0&sid=0&gid=0"
const invalidCsv = "UserName,CourseCode,Status\nQA04D_NOT_A_REAL_USER,QA04D_NOT_A_REAL_COURSE,9\n"

Then("I can open the modern course user importer safely", async ({ page }) => {
  await page.locator('a[href="/admin/course-user-import"]').first().click()
  await expect(page).toHaveURL(/\/admin\/course-user-import(?:\?|$)/)
  await expect(page.locator('.app-breadcrumb a[href="/admin/courses"]')).toBeVisible()
  const file = page.locator('input[name="import_file"]')
  const preview = page.locator('button[name="preview_import"]')
  await expect(page.locator('input[name="subscribe"]')).toBeChecked()
  await expect(page.locator('input[name="unsubscribe"]')).not.toBeChecked()
  await expect(preview).toBeDisabled()
  await file.setInputFiles({ name: "invalid.csv", mimeType: "text/csv", buffer: Buffer.from(invalidCsv) })
  await expect(preview).toBeEnabled()
  const [response] = await Promise.all([
    page.waitForResponse(
      (response) => response.url().includes("/admin/course-user-import-data") && response.request().method() === "POST",
    ),
    preview.click(),
  ])
  expect(response.ok()).toBe(true)
  expect((await response.json()).validated).toBe(false)
  await expect(page.getByTestId("course-user-import-results")).toBeVisible()
  await expect(page.locator('button[name="confirm_import"]')).toHaveCount(0)
  await page.goto("/main/admin/course_user_import.php")
  await expect(page).toHaveURL(/\/admin\/course-user-import(?:\?|$)/)
})

Then("the administrative course user importer denies access", async ({ page }) => {
  const response = await page.request.post(endpoint, {
    multipart: {
      mode: "preview",
      subscribe: "1",
      unsubscribe: "0",
      import_file: { name: "invalid.csv", mimeType: "text/csv", buffer: Buffer.from(invalidCsv) },
    },
    headers: { "Sec-Fetch-Site": "same-origin" },
    maxRedirects: 0,
  })
  expect([302, 303, 401, 403]).toContain(response.status())
})
