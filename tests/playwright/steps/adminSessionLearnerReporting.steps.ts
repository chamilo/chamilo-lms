import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can follow a session learner report and return to the session overview", async ({ page }) => {
  const links = page.locator('a[href*="/admin/session-overview?id_session="]')
  await expect(links.first()).toBeVisible()
  const ids = await links.evaluateAll((anchors) => [
    ...new Set(anchors.map((anchor) => new URL((anchor as HTMLAnchorElement).href).searchParams.get("id_session"))),
  ])
  const candidate = await page.evaluate(async (sessionIds) => {
    for (const id of sessionIds) {
      if (!id || !/^\d+$/.test(id)) continue
      const response = await fetch(`/admin/session-overview-data/${id}?cid=0&sid=0&gid=0`, {
        headers: { Accept: "application/json" },
      })
      if (!response.ok) continue
      const data = await response.json()
      if (!data.courses?.length) continue
      for (const user of data.users || []) {
        if (user.drhUrl || !user.reportingUrl) continue
        const query = new URLSearchParams({ section: "learner-detail", userId: String(user.userId) })
        const report = await fetch(`/api/global-reporting/report?${query}`, { headers: { Accept: "application/json" } })
        if (!report.ok) continue
        const details = await report.json()
        if (details.items?.some((item) => String(item.sessionId) === id && item.subscribed !== false)) {
          return { id, userId: user.userId, url: user.reportingUrl }
        }
      }
    }
    return null
  }, ids)
  expect(candidate, "A manageable session with a learner and a course is required").not.toBeNull()
  if (!candidate) throw new Error("No eligible session on the session list")
  const { id, userId, url } = candidate
  await page.goto(`/admin/session-overview?id_session=${id}`)
  await page.locator(`a[href="${url}"]`).first().click()
  await expect(page).toHaveURL(new RegExp(`/reporting/learners/${userId}\\?`))
  await expect(page.getByTestId("learner-session-origin")).toBeVisible()
  await expect(page.locator(`.app-breadcrumb a[href*="/admin/session-overview?id_session=${id}"]`)).toBeVisible()
  const course = page.locator(`a[href*="/reporting/learners/${userId}/courses/"][href*="sid=${id}&"]`).first()
  await expect(course).toBeVisible()
  await course.click()
  await expect(page).toHaveURL(/\/reporting\/learners\/\d+\/courses\/\d+/)
  expect(new URL(page.url()).searchParams.get("returnOverviewSessionId")).toBe(id)
  await expect(page.locator(`.app-breadcrumb a[href*="/admin/session-overview?id_session=${id}"]`)).toBeVisible()
  await page.locator(`.app-breadcrumb a[href*="/reporting/learners/${userId}?"]`).click()
  await expect(page.getByTestId("learner-session-origin")).toBeVisible()
  await page.getByTestId("learner-session-origin").getByRole("link").click()
  await expect(page).toHaveURL(new RegExp(`/admin/session-overview\\?id_session=${id}(?:&|$)`))
})
