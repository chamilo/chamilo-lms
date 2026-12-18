import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()

When("I inspect skill badge administration", async ({ page }) => {
  const result = await page.request.get("/admin/skill-definition-data")
  expect(result.ok()).toBeTruthy()
  const data = await result.json()
  const skill = data.items.find((item: { id: number; canEdit: boolean }) => item.canEdit && item.id > 1)
  expect(skill, "An editable test skill must exist").toBeTruthy()
  await page.goto(`/main/skills/skill_badge_create.php?id=${skill.id}`)
  await expect(page).toHaveURL(new RegExp(`/admin/skill-badges/${skill.id}/edit`))
  await expect(page.getByTestId("skill-badge-form")).toBeVisible()
  await expect(page.getByTestId("skill-badge-save")).toBeDisabled()
  const before = await page.request.get(`/admin/skill-badge-data/${skill.id}`)
  expect(before.ok()).toBeTruthy()
  const original = (await before.json()).asset
  const legacy = await page.request.post(`/main/skills/skill_badge_create.php?id=${skill.id}`, { maxRedirects: 0 })
  expect(legacy.status()).toBe(405)
  await page.goto(`/admin/skill-badge-studio/${skill.id}`)
  await expect(page.locator("#badge-form")).toBeVisible()
  await expect(page.locator("#btn-open-badge-studio")).toBeVisible()
  await page.locator("#btn-open-badge-studio").click()
  await expect(page.locator("#studio-template")).toBeVisible()
  const after = await page.request.get(`/admin/skill-badge-data/${skill.id}`)
  expect(after.ok()).toBeTruthy()
  expect((await after.json()).asset).toBe(original)
  await page.goto(`/admin/skill-badges/${skill.id}/edit`)
  await expect(page.getByTestId("skill-badge-form")).toBeVisible()
})
