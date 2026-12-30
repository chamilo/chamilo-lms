import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can open both session edit tabs and return to the overview", async ({ page }) => {
  const links = page.locator('a[href*="/admin/session-edit?id_session="]')
  await expect(links.first()).toBeVisible()
  const ids = await links.evaluateAll((anchors) =>
    anchors.map((anchor) => new URL((anchor as HTMLAnchorElement).href).searchParams.get("id_session")),
  )
  const candidate = await page.evaluate(async (sessionIds) => {
    for (const id of sessionIds) {
      if (!id || !/^\d+$/.test(id)) continue
      const response = await fetch(`/admin/session-edit-data/${id}?cid=0&sid=0&gid=0`, {
        headers: { Accept: "application/json" },
      })
      if (!response.ok) continue
      const data = await response.json()
      if (data.fields && !data.extraFields?.legacyRequired) return { id, title: data.fields.title }
    }
    return null
  }, ids)
  expect(candidate, "A manageable test session with supported extra fields is required").not.toBeNull()
  if (!candidate) throw new Error("No eligible session on the session list")
  const { id, title } = candidate
  await page.locator(`a[href="/admin/session-edit?id_session=${id}"]`).first().click()
  await expect(page.locator("#title")).toHaveValue(title)
  await page.locator("#session-edit-catalogue-tab").click()
  await expect(page).toHaveURL(/view=catalogue_access/)
  await expect(page.locator("#selected_usergroups")).toBeVisible()
  await expect(page.locator("#session-catalogue-save")).toBeDisabled()
  await page.locator("#session-edit-general-tab").click()
  await expect(page.locator("#title")).toHaveValue(title)
  await page.locator("#session-edit-back").click()
  await expect(page).toHaveURL(new RegExp(`/admin/session-overview\\?id_session=${id}(?:&|$)`))
  await page.goto(`/main/session/session_edit.php?id=${id}&view=catalogue_access`)
  await expect(page).toHaveURL(/\/admin\/session-edit\?.*view=catalogue_access/)
  await expect(page.locator("#selected_usergroups")).toBeVisible()
})
