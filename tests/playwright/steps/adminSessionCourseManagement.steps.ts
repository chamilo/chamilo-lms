import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can navigate between the session overview, course list and course settings", async ({ page }) => {
  const links = page.locator('a[href*="/admin/session-overview?id_session="]')
  await expect(links.first()).toBeVisible()
  const ids = await links.evaluateAll((anchors) => [
    ...new Set(anchors.map((anchor) => new URL((anchor as HTMLAnchorElement).href).searchParams.get("id_session"))),
  ])
  // Use an existing session containing a course. This browser test never writes application data.
  const candidate = await page.evaluate(async (sessionIds) => {
    for (const id of sessionIds) {
      if (!id || !/^\d+$/.test(id)) continue
      const response = await fetch(`/admin/session-courses-data/${id}?limit=1&cid=0&sid=0&gid=0`, {
        headers: { Accept: "application/json" },
      })
      if (!response.ok) continue
      const data = await response.json()
      if (data.items?.length && !data.readOnly) return { sessionId: id, courseId: data.items[0].id, title: data.title }
    }
    return null
  }, ids)
  expect(candidate, "A manageable test session with a course is required on the session list").not.toBeNull()
  if (!candidate) throw new Error("No eligible session on the session list")
  const { sessionId, courseId, title } = candidate
  await page.goto(`/admin/session-overview?id_session=${sessionId}`)
  await expect(page.getByRole("heading", { name: title })).toBeVisible()
  await page.locator(`a[href*="/admin/session-course-list?id_session=${sessionId}"]`).first().click()
  await expect(page).toHaveURL(/\/admin\/session-course-list\?/)
  await expect(page.getByText(title, { exact: true }).first()).toBeVisible()
  const edit = page
    .locator(`a[href*="/admin/session-course-edit"][href*="course_id=${courseId}&"][href*="from=course-list"]`)
    .first()
  await expect(edit).toBeVisible()
  await edit.click()
  await expect(page).toHaveURL(/\/admin\/session-course-edit\?/)
  await expect(page.getByText(title, { exact: true }).first()).toBeVisible()
  await expect(page.locator('button[name="session_course_edit_back"]')).toBeVisible()
  await expect(page.locator('button[name="session_course_edit_save"]')).toBeDisabled()
  await expect(page.locator(`a[href*="/admin/session-overview?id_session=${sessionId}"]`).first()).toBeVisible()
  await page.locator('button[name="session_course_edit_back"]').click()
  await expect(page).toHaveURL(new RegExp(`/admin/session-course-list\\?id_session=${sessionId}(?:&|$)`))
  await page.goto(`/main/session/session_course_list.php?id_session=${sessionId}`)
  await expect(page).toHaveURL(new RegExp(`/admin/session-course-list\\?id_session=${sessionId}(?:&|$)`))
})
