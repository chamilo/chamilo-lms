import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can open a session membership import form and return to the session overview", async ({ page }) => {
  const links = page.locator('a[href*="/admin/session-overview?id_session="]')
  await expect(links.first()).toBeVisible()
  const ids = await links.evaluateAll((anchors) => [
    ...new Set(anchors.map((anchor) => new URL((anchor as HTMLAnchorElement).href).searchParams.get("id_session"))),
  ])
  const candidate = await page.evaluate(async (sessionIds) => {
    for (const id of sessionIds) {
      if (!id || !/^\d+$/.test(id)) continue
      const response = await fetch(`/admin/session-user-import-data/${id}?cid=0&sid=0&gid=0`, {
        headers: { Accept: "application/json" },
      })
      if (!response.ok) continue
      const data = await response.json()
      if (data.readOnly === false) return { id, title: data.title }
    }
    return null
  }, ids)
  expect(candidate, "A manageable session is required").not.toBeNull()
  if (!candidate) throw new Error("No eligible session")
  await page.goto(`/admin/session-overview?id_session=${candidate.id}`)
  await page.locator(`a[href*="/admin/session-user-import?id_session=${candidate.id}"]`).first().click()
  await expect(page).toHaveURL(/\/admin\/session-user-import\?/)
  await expect(page.getByText(candidate.title, { exact: true }).first()).toBeVisible()
  await expect(page.getByRole("button", { name: "Choose file", exact: true })).toBeVisible()
  await expect(page.locator('input[name="import_file"]')).toBeAttached()
  await expect(page.locator('button[type="submit"]')).toBeDisabled()
  await page.locator('input[name="import_file"]').setInputFiles({
    name: "qa-membership.csv",
    mimeType: "text/csv",
    buffer: Buffer.from("username\nqa-user\n"),
  })
  await expect(page.getByText("qa-membership.csv", { exact: true })).toBeVisible()
  await expect(page.locator('button[type="submit"]')).toBeEnabled()
  await page.getByRole("button", { name: "Back", exact: true }).first().click()
  await expect(page).toHaveURL(new RegExp(`/admin/session-overview\\?id_session=${candidate.id}(?:&|$)`))
})

Then("I can inspect the HRM CSV import form", async ({ page }) => {
  await expect(page.getByRole("button", { name: "Choose file", exact: true })).toBeVisible()
  await expect(page.locator('input[name="import_file"]')).toBeAttached()
  await expect(page.getByText("Username,SessionName", { exact: false }).first()).toBeVisible()
  await expect(page.locator('button[type="submit"]')).toBeDisabled()
})
