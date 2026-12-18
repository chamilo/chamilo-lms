import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can open a session learner's course access form and return to the session overview", async ({ page }) => {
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
      const user = data.users?.find((item) => item.coursesUrl && !item.drhUrl)
      if (data.courses?.length && !data.readOnly && user) {
        return { sessionId: id, userId: user.userId, title: data.title, label: user.label, url: user.coursesUrl }
      }
    }
    return null
  }, ids)
  expect(candidate, "A manageable session with courses and learners is required").not.toBeNull()
  if (!candidate) throw new Error("No eligible session on the session list")
  const { sessionId, userId, title, label, url } = candidate
  await page.goto(`/admin/session-overview?id_session=${sessionId}`)
  await expect(page.getByRole("heading", { name: title })).toBeVisible()
  await page.locator(`a[href="${url}"]`).first().click()
  await expect(page).toHaveURL(/\/admin\/session-user-courses\?/)
  await expect(page.getByText(title, { exact: true }).first()).toBeVisible()
  await expect(page.getByText(label, { exact: true }).first()).toBeVisible()
  await expect(page.locator('button[name="session_user_courses_save"]')).toBeDisabled()
  await expect(page.locator(`a[href*="/admin/session-overview?id_session=${sessionId}"]`).first()).toBeVisible()
  await page.locator('button[name="session_user_courses_back"]').click()
  await expect(page).toHaveURL(new RegExp(`/admin/session-overview\\?id_session=${sessionId}(?:&|$)`))
  await page.goto(`/main/session/session_course_user.php?id_session=${sessionId}&id_user=${userId}`)
  await expect(page).toHaveURL(/\/admin\/session-user-courses\?/)
})
