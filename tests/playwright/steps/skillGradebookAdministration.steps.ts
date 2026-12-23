import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()

type GradebookRow = { id: number; hasCertificate: boolean; skillIds: number[]; sessionId: number }

When("I inspect skill and gradebook administration", async ({ page }) => {
  const endpoint = "/admin/skill-gradebook-data"
  const response = await page.request.get(endpoint)
  expect(response.ok()).toBeTruthy()
  const result = await response.json()
  const rows = result.items as GradebookRow[]
  expect(new Set(rows.map((row) => row.id)).size).toBe(rows.length)
  const retired = await page.request.get("/main/inc/ajax/model.ajax.php?a=get_gradebooks", { maxRedirects: 0 })
  expect(retired.status()).toBe(410)
  const legacyPost = await page.request.post("/main/skills/skills_gradebook.php", { maxRedirects: 0 })
  expect(legacyPost.status()).toBe(405)
  const editable = rows.find((row) => row.hasCertificate)
  if (editable && result.canEdit) {
    await page.goto(`/main/skills/skills_gradebook.php?action=add_skill&id=${editable.id}`)
    await expect(page).toHaveURL(new RegExp(`/admin/skill-gradebooks/${editable.id}/edit`))
    await expect(page.getByTestId("skill-gradebook-form")).toBeVisible()
    await expect(page.getByTestId("skill-gradebook-save")).toBeVisible()
  }
  const noCertificate = rows.find((row) => !row.hasCertificate)
  if (noCertificate && result.canEdit) {
    await page.goto(`/admin/skill-gradebooks/${noCertificate.id}/edit`)
    await expect(page.getByTestId("skill-gradebook-form")).toBeVisible()
    await expect(page.getByTestId("skill-gradebook-save")).toHaveCount(0)
  }
  await page.goto("/admin/skill-gradebooks")
  await expect(page.getByTestId("skill-gradebook-list")).toBeVisible()
})
