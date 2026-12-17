import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When } = createBdd()

When("I preview skill CSV files without importing", async ({ page }) => {
  const input = page.locator('input[name="import_file"]')
  const button = page.getByTestId("skill-import-preview-button")
  const prefix = `QA09B-${Date.now()}`
  await input.setInputFiles({
    name: "valid.csv",
    mimeType: "text/csv",
    buffer: Buffer.from(`id,parent_id,title,description\n3,2,${prefix}-child,\n2,1,${prefix}-parent,\n`),
  })
  const preview = page.waitForResponse(
    (response) => new URL(response.url()).pathname === "/admin/skill-import-data/preview",
  )
  await button.click()
  const valid = await preview
  expect(valid.ok()).toBeTruthy()
  const data = await valid.json()
  expect(data.items.map((item: { id: number }) => item.id)).toEqual([2, 3])
  await expect(page.getByTestId("skill-import-preview")).toContainText(`${prefix}-child`)
  await expect(page.getByTestId("skill-import-commit-button")).toBeVisible()
  await input.setInputFiles({
    name: "invalid.csv",
    mimeType: "text/csv",
    buffer: Buffer.from(`id,parent_id,title\n2,99,${prefix}-invalid\n`),
  })
  const rejected = page.waitForResponse(
    (response) => new URL(response.url()).pathname === "/admin/skill-import-data/preview",
  )
  await button.click()
  expect((await rejected).status()).toBe(422)
  await expect(page.getByTestId("skill-import-commit-button")).toHaveCount(0)
  await expect(page.getByTestId("skill-import-error")).toBeVisible()
  const legacy = await page.request.post("/main/skills/skills_import.php", { maxRedirects: 0 })
  expect(legacy.status()).toBe(405)
  // Both previews must be read-only, including the valid one.
  const definitions = await page.request.get("/admin/skill-definition-data")
  expect(definitions.ok()).toBeTruthy()
  expect((await definitions.json()).items.some((item: { title: string }) => item.title.startsWith(prefix))).toBeFalsy()
})

When("I import temporary skills from a CSV file", async ({ page }) => {
  const prefix = `QA09B-${Date.now()}`
  const origin = new URL(page.url()).origin
  const input = page.locator('input[name="import_file"]')
  await input.setInputFiles({
    name: "skills.csv",
    mimeType: "text/csv",
    buffer: Buffer.from(`id,parent_id,title,description\n3,2,${prefix}-child,\n2,1,${prefix}-parent,\n`),
  })
  await page.getByTestId("skill-import-preview-button").click()
  await expect(page.getByTestId("skill-import-preview")).toBeVisible()
  await page.getByTestId("skill-import-commit-button").click()
  const commit = page.waitForResponse(
    (response) => new URL(response.url()).pathname === "/admin/skill-import-data/commit",
  )
  await page.locator(".p-confirmdialog-accept-button").click()
  const response = await commit
  expect(response.status()).toBe(201)
  const result = await response.json()
  const items = result.items as { sourceId: number; skillId: number; title: string }[]
  expect(result.created).toBe(2)
  const parent = items.find((item) => item.sourceId === 2)
  const child = items.find((item) => item.sourceId === 3)
  try {
    expect(parent?.skillId).toBeGreaterThan(0)
    expect(child?.skillId).toBeGreaterThan(0)
    expect(parent?.skillId).not.toBe(child?.skillId)
    const definitions = await page.request.get("/admin/skill-definition-data")
    expect(definitions.ok()).toBeTruthy()
    const rows = (await definitions.json()).items as { id: number; title: string; parents: string[] }[]
    expect(rows.find((row) => row.id === child?.skillId)?.parents).toContain(`${prefix}-parent`)
    await expect(page.getByTestId("skill-import-result")).toContainText(`${prefix}-child`)
  } finally {
    // Use a disposable test database. Physical skill deletion is intentionally unavailable.
    for (const item of items) {
      if (!Number.isInteger(item.skillId) || item.skillId < 1) continue
      const disabled = await page.request.post(`/admin/skill-definition-data/${item.skillId}/status`, {
        data: { enabled: false },
        headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
      })
      expect(disabled.ok()).toBeTruthy()
    }
  }
})
