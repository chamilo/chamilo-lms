import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can manage disposable careers and promotions without deleting sessions", async ({ page }) => {
  const prefix = `QA05 career ${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
  const renamed = `${prefix} edited`
  const promotion = `${prefix} promotion`
  const headers = { Accept: "application/json", "Sec-Fetch-Site": "same-origin" }
  const root = "/admin/career-management-data"
  const context = { cid: "0", sid: "0", gid: "0" }

  async function search(kind: string) {
    await page.goto(`/admin/${kind}`)
    await page.locator("#career-search").fill(prefix)
    await page.locator('form button[type="submit"]').click()
  }

  function row(title: string) {
    return page.getByRole("row").filter({ has: page.getByRole("cell", { name: title, exact: true }) })
  }

  async function action(title: string, operation: "Copy" | "Delete") {
    const target = row(title)
    await expect(target).toHaveCount(1)
    await target.getByRole("button", { name: operation, exact: true }).click()
    await page.getByRole("button", { name: "Yes", exact: true }).click()
  }

  // Clean up only the unique records created by this scenario, even after a failed assertion.
  async function cleanup() {
    for (const kind of ["promotions", "careers"]) {
      const response = await page.request.get(`${root}/${kind}`, {
        headers,
        params: { ...context, q: prefix, limit: "100" },
      })
      expect(response.ok()).toBeTruthy()
      const { items } = await response.json()
      for (const item of items) {
        if (!item.title.startsWith(prefix)) continue
        const url = `${root}/${kind}/structure/${item.id}`
        const preview = await page.request.get(url, { headers, params: context })
        expect(preview.ok()).toBeTruthy()
        const state = await preview.json()
        expect(state.sessionCount).toBe(0)
        const deleted = await page.request.post(`${url}/delete`, {
          headers,
          params: context,
          data: { revision: state.revision },
        })
        expect(deleted.ok()).toBeTruthy()
      }
    }
  }

  try {
    await page.goto("/admin/careers/add")
    await page.locator("#career-title").fill(prefix)
    await page.locator('form button[type="submit"]').click()
    await expect(page).toHaveURL(/\/admin\/careers$/)
    await search("careers")
    await row(prefix).locator('a[href$="/edit"]').click()
    await expect(page.locator("#career-title")).toHaveValue(prefix)
    await page.locator("#career-title").fill(renamed)
    await page.locator('form button[type="submit"]').click()
    await expect(page).toHaveURL(/\/admin\/careers$/)
    await search("careers")
    await action(renamed, "Copy")
    await expect(page.getByText("Item copied", { exact: true })).toBeVisible()
    await expect(row(`${renamed} Copy`)).toHaveCount(1)
    await action(`${renamed} Copy`, "Delete")
    await expect(row(`${renamed} Copy`)).toHaveCount(0)

    await page.goto("/admin/promotions/add")
    await page.locator("#career-title").fill(promotion)
    await page.locator("#career-parent").click()
    await page.getByRole("option", { name: renamed, exact: true }).click()
    await page.locator('form button[type="submit"]').click()
    await expect(page).toHaveURL(/\/admin\/promotions$/)
    await search("promotions")
    await action(promotion, "Copy")
    await expect(page.getByText("Item copied", { exact: true })).toBeVisible()
    await expect(row(`${promotion} Copy`)).toHaveCount(1)
    await action(`${promotion} Copy`, "Delete")
    await expect(row(`${promotion} Copy`)).toHaveCount(0)
    await action(promotion, "Delete")
    await expect(row(promotion)).toHaveCount(0)
    await search("careers")
    await action(renamed, "Delete")
    await expect(row(renamed)).toHaveCount(0)
  } finally {
    await cleanup()
  }
})
