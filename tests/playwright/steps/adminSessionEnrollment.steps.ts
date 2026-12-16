import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can open and use the session enrollment steps without saving", async ({ page }) => {
  const link = page.locator('a[href*="/admin/session-add-courses?id_session="]').first()
  await expect(link).toBeVisible()
  const href = await link.getAttribute("href")
  const id = new URL(href!, page.url()).searchParams.get("id_session")
  expect(id).toMatch(/^\d+$/)
  await link.click()
  await expect(page).toHaveURL(/\/admin\/session-add-courses\?/)
  await expect(page.getByTestId("session-enrollment-title")).toBeVisible()
  const title = await page.getByTestId("session-enrollment-title").textContent()
  const search = page.locator("#session-enrollment-search")
  await search.fill("QA05NORESULT" + Date.now())
  const response = page.waitForResponse(
    (res) => res.url().includes(`/admin/session-enrollment-data/${id}/courses?`) && res.request().method() === "GET",
  )
  await page.locator('button[name="session_enrollment_search"]').click()
  expect((await response).status()).toBe(200)
  await expect(page.getByTestId("session-enrollment-available").getByRole("checkbox")).toHaveCount(0)
  await expect(page.locator('button[name="session_enrollment_submit"]')).toBeDisabled()
  await page.goto(`/admin/session-add-users?id_session=${id}`)
  await expect(page.getByTestId("session-enrollment-title")).toHaveText(title ?? "")
  await expect(page.locator('button[name="session_enrollment_submit"]')).toBeDisabled()
  await expect(page.getByTestId("session-enrollment-selected")).toBeVisible()
  await expect(page.locator('button[name="session_enrollment_previous"]')).toBeDisabled()
  await expect(page.locator('button[name="session_enrollment_next"]')).toHaveAttribute("aria-label", /.+/)
  const classes = page.locator('button[name="session_enrollment_classes"]')
  await expect(classes).toBeVisible()
  const classResponse = page.waitForResponse(
    (res) => res.url().includes(`/admin/session-enrollment-data/${id}/classes?`) && res.request().method() === "GET",
  )
  await classes.click()
  expect((await classResponse).status()).toBe(200)
  await expect(page.getByTestId("session-enrollment-title")).toHaveText(title ?? "")
  await page.locator('button[name="session_enrollment_users"]').click()
  await expect(page.getByTestId("session-enrollment-title")).toHaveText(title ?? "")
  const teachersSource = page.getByTestId("session-copy-teachers-source")
  const studentsSource = page.getByTestId("session-copy-students-source")
  const studentsDestination = page.getByTestId("session-copy-students-destination-selected")
  const directList = page.getByTestId("session-enrollment-available")
  const teachersButton = page.locator('button[name="session_enrollment_copy_teachers"]')
  const studentsButton = page.locator('button[name="session_enrollment_copy_students"]')

  await teachersButton.click()
  await expect(teachersSource).toBeVisible()
  await expect(page.getByTestId("session-copy-teachers-destination")).toBeVisible()
  await expect(directList).toBeHidden()
  await expect(page).toHaveURL(/\/admin\/session-add-users\?/)
  await expect(page.getByTestId("session-enrollment-title")).toHaveText(title ?? "")

  await studentsButton.click()
  await expect(studentsSource).toBeVisible()
  await expect(page.getByTestId("session-copy-students-destination")).toBeVisible()
  await expect(teachersSource).toHaveCount(1)
  await expect(teachersSource).toBeHidden()
  await expect(studentsDestination).toContainText(title?.trim() ?? "")
  await expect(page.locator('button[name="session_copy_students_submit"]')).toBeDisabled()

  // Change only the local selection; no enrollment is submitted.
  await studentsDestination.getByRole("button").first().click()
  await expect(studentsDestination).not.toContainText(title?.trim() ?? "")

  await classes.click()
  await expect(directList).toBeVisible()
  await expect(teachersSource).toHaveCount(1)
  await expect(studentsSource).toHaveCount(1)
  await expect(teachersSource).toBeHidden()
  await expect(studentsSource).toBeHidden()

  await page.locator('button[name="session_enrollment_users"]').click()
  await expect(directList).toBeVisible()
  await expect(teachersSource).toBeHidden()
  await expect(studentsSource).toBeHidden()

  await teachersButton.click()
  await expect(teachersSource).toBeVisible()
  await expect(studentsSource).toBeHidden()
  await expect(directList).toBeHidden()
  await studentsButton.click()
  await expect(studentsSource).toBeVisible()
  await expect(teachersSource).toBeHidden()
  await expect(studentsDestination).not.toContainText(title?.trim() ?? "")
  await expect(directList).toBeHidden()
  await expect(page.getByTestId("session-enrollment-title")).toHaveText(title ?? "")
  await expect(page).toHaveURL(/\/admin\/session-add-users\?/)
  await page.goto(`/admin/session-overview?id_session=${id}`)
  await expect(page.getByRole("heading", { name: title?.trim() })).toBeVisible()
  await expect(page.locator(`a[href*="/main/session/resume_session.php?id_session=${id}"]`)).toBeVisible()
})

Then("the administrative session enrollment endpoints deny access", async ({ page }) => {
  const statuses = await page.evaluate(async () => {
    const path = "/admin/session-enrollment-data/1/users?cid=0&sid=0&gid=0"
    const response = await fetch(path, { headers: { Accept: "application/json" } })
    const post = await fetch(path, {
      method: "POST",
      headers: { Accept: "application/json", "Content-Type": "application/json" },
      body: JSON.stringify({ ids: [] }),
    })
    return [response.status, post.status]
  })
  expect(statuses).toEqual([403, 403])
})
