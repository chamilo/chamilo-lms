import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()
const headers = { "Sec-Fetch-Site": "same-origin", Accept: "application/json" }

Then("the administrative course request bookmarks use the Vue pages", async ({ page }) => {
  const endpoint = "/admin/course-request-data"
  const result = await page.request.get(endpoint, { headers })
  expect(result.ok()).toBeTruthy()
  const config = await result.json()
  for (const [legacy, slug] of [
    ["review", "pending"],
    ["accepted", "accepted"],
    ["rejected", "rejected"],
  ]) {
    await page.goto(`/main/admin/course_request_${legacy}.php`)
    await expect(page).toHaveURL(new RegExp(`/admin/course-requests/${slug}(?:[?#]|$)`))
    if (!config.enabled) {
      await expect(
        page.locator('a[href="/admin/settings/search_settings?keyword=course_validation"]').first(),
      ).toBeVisible()
    } else {
      await expect(page.locator('input[name="keyword"]')).toBeVisible()
      for (const tab of ["pending", "accepted", "rejected"]) {
        await expect(page.locator(`[role="tab"][href="/admin/course-requests/${tab}"]`)).toBeVisible()
      }
    }
  }
  if (config.enabled) {
    await page.goto("/admin/courses")
    for (const slug of ["pending", "accepted", "rejected"]) {
      await expect(page.locator(`a[href="/admin/course-requests/${slug}"]:visible`).first()).toBeVisible()
    }
  }
  // Do not change portal settings, real requests or send emails in the browser suite.
})

Then("the administrative course request API denies access", async ({ page }) => {
  const endpoint = "/admin/course-request-data"
  expect((await page.request.get(endpoint, { headers })).status()).toBe(403)
  expect((await page.request.get(`${endpoint}/1`, { headers })).status()).toBe(403)
  expect(
    (
      await page.request.post(`${endpoint}/action`, { headers, data: { action: "delete", status: 2, ids: [1] } })
    ).status(),
  ).toBe(403)
})
