import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()
const headers = { "Sec-Fetch-Site": "same-origin", Accept: "application/json" }

Then("the independent administrative course creation form is displayed", async ({ page }) => {
  await expect(page).toHaveURL(/\/admin\/course-add(?:[?#]|$)/)
  await expect(page.locator('input[name="title"]')).toBeVisible()
  const response = await page.request.get("/admin/course-add-data", { headers })
  expect(response.ok()).toBeTruthy()
  const data = await response.json()
  await expect(page.locator('input[name="visual_code"]')).toHaveCount(data.hideCode ? 0 : 1)
  await expect(page.locator('input[name="department_name"]')).toBeVisible()
  await expect(page.locator('input[name="department_url"]')).toBeVisible()
  await expect(page.locator('input[name="disk_quota"]')).toBeVisible()
  await expect(page.locator('input[name="video_url"]')).toBeVisible()
  await expect(page.locator('input[name="duration"]')).toHaveCount(data.showDuration ? 1 : 0)
  await expect(page.locator('input[name="visibility"]')).toHaveCount(5)
  expect(data.defaultLanguage).toBeTruthy()
})

Then("the administrative course creation API rejects an invalid selection", async ({ page }) => {
  const response = await page.request.get("/admin/course-add-data", { headers })
  expect(response.ok()).toBeTruthy()
  const data = await response.json()
  const result = await page.request.post("/admin/course-add-action?cid=0&sid=0&gid=0", {
    headers,
    form: {
      title: "QA rejected administrative course",
      course_language: data.defaultLanguage,
      room_id: "not-an-id",
      visibility: "2",
      subscribe: "1",
      unsubscribe: "0",
      disk_quota: "320",
      ...(data.categoryRequired && data.categories.length
        ? { "course_categories[]": String(data.categories[0].value) }
        : {}),
    },
  })
  expect(result.status()).toBe(400)
})

Then("the administrative course creation API denies access", async ({ page }) => {
  for (const url of ["/admin/course-add-data", "/admin/course-add-search-data?type=teachers&q=admin"]) {
    const response = await page.request.get(url, { headers })
    expect(response.status()).toBe(403)
  }
  const result = await page.request.post("/admin/course-add-action", {
    headers,
    form: { title: "QA unauthorized administrative course" },
  })
  expect(result.status()).toBe(403)
})
