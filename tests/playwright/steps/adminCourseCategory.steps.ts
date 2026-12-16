import { randomBytes } from "node:crypto"
import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then, After } = createBdd()
const dataPath = "/admin/course-category-data"
const listPath = "/admin/course-categories"
const headers = { "Sec-Fetch-Site": "same-origin", Accept: "application/json" }
const created = new WeakMap<Page, { id: number; code: string }[]>()

async function createCategory(page: Page, code: string, title: string, parent: number) {
  const url = parent ? `${listPath}/${parent}` : listPath
  await page.goto(url)
  const add = page.locator(`a[href="${listPath}/new${parent ? `?parent=${parent}` : ""}"]`)
  await expect(add).toBeVisible()
  await add.click()
  await expect(page.locator('input[name="code"]')).toBeVisible()
  await page.locator('input[name="code"]').fill(code)
  await page.locator('input[name="title"]').fill(title)
  const [response] = await Promise.all([
    page.waitForResponse((r) => new URL(r.url()).pathname === `${dataPath}/save/0` && r.request().method() === "POST"),
    page
      .locator("form")
      .filter({ has: page.locator('input[name="code"]') })
      .locator('button[type="submit"]')
      .click(),
  ])
  expect(response.status()).toBe(201)
  const { id } = await response.json()
  expect(Number.isInteger(id) && id > 0).toBeTruthy()
  created.get(page)!.push({ id, code })
  await expect(page).toHaveURL(new RegExp(`${url}(?:[?#]|$)`))
  return id as number
}

async function removeCategory(page: Page, id: number, parent: number) {
  const row = page.locator("tr").filter({ has: page.locator(`a[href="${listPath}/${id}/edit"]`) })
  await expect(row).toBeVisible()
  await row.locator("button:has(.mdi-delete)").click()
  const dialog = page.locator(".p-confirmdialog, [role='alertdialog']")
  const [response] = await Promise.all([
    page.waitForResponse(
      (r) => new URL(r.url()).pathname === `${dataPath}/delete/${id}` && r.request().method() === "POST",
    ),
    dialog
      .getByRole("button", { name: /^(Yes|Oui|Sí|Delete|Supprimer|Eliminar)$/i })
      .first()
      .click(),
  ])
  expect(response.status()).toBe(200)
  await expect(row).toHaveCount(0)
  const remaining = await (await page.request.get(`${dataPath}?parent=${parent}`, { headers })).json()
  expect(remaining.items.some((item: { id: number }) => item.id === id)).toBeFalsy()
}

When("I manage a synthetic course category tree through the Vue administration", async ({ page }) => {
  created.set(page, [])
  const code = `QA02B${randomBytes(4).toString("hex").toUpperCase()}`
  await page.goto("/admin/courses")
  const menu = page.locator(`a[href="${listPath}"]`).first()
  await expect(menu).toBeVisible()
  await menu.click()
  await expect(page).toHaveURL(new RegExp(`${listPath}(?:[?#]|$)`))
  const root = await createCategory(page, `${code}R`, `QA root ${code}`, 0)
  const a = await createCategory(page, `${code}A`, `QA child A ${code}`, root)
  const b = await createCategory(page, `${code}B`, `QA child B ${code}`, root)

  const rowB = page.locator("tr").filter({ has: page.locator(`a[href="${listPath}/${b}/edit"]`) })
  await expect(rowB).toBeVisible()
  const [move] = await Promise.all([
    page.waitForResponse(
      (r) => new URL(r.url()).pathname === `${dataPath}/move/${b}` && r.request().method() === "POST",
    ),
    rowB.locator("button:has(.mdi-arrow-up)").click(),
  ])
  expect(move.status()).toBe(200)
  const list = await (await page.request.get(`${dataPath}?parent=${root}`, { headers })).json()
  expect(list.items.map((item: { id: number }) => item.id)).toEqual([b, a])

  await page.locator(`a[href="${listPath}/${a}/edit"]`).click()
  const titleInput = page.locator('input[name="title"]')
  await expect(titleInput).toHaveValue(`QA child A ${code}`)
  await titleInput.fill(`QA edited ${code}`)
  const [updated] = await Promise.all([
    page.waitForResponse(
      (r) => new URL(r.url()).pathname === `${dataPath}/save/${a}` && r.request().method() === "POST",
    ),
    page
      .locator("form")
      .filter({ has: page.locator('input[name="code"]') })
      .locator('button[type="submit"]')
      .click(),
  ])
  expect(updated.status()).toBe(200)
  await expect(page).toHaveURL(new RegExp(`${listPath}/${root}(?:[?#]|$)`))
  await expect(page.locator(`a[href="${listPath}/${a}"]`)).toContainText(`QA edited ${code}`)
  await removeCategory(page, a, root)
  await removeCategory(page, b, root)

  // The root list may be paginated. Clean it up through its verified ID in the after hook.
  const empty = await (await page.request.get(`${dataPath}?parent=${root}`, { headers })).json()
  expect(empty.items).toEqual([])
})

Then("the administrative category data is denied to my account", async ({ page }) => {
  const response = await page.request.get(dataPath, { headers })
  expect(response.status()).toBe(403)
  await page.goto(listPath)
  await expect(page.locator(`a[href="${listPath}/new"]`)).toHaveCount(0)
})

After({ tags: "@admin-course-categories" }, async ({ page }) => {
  const items = created.get(page) || []
  for (const item of [...items].reverse()) {
    const response = await page.request.get(`${dataPath}/form/${item.id}`, { headers })
    if ([403, 404].includes(response.status())) continue
    expect(response.ok(), `Cannot verify category ${item.id} for cleanup`).toBeTruthy()
    const current = await response.json()
    expect(current.category.code).toBe(item.code)
    const children = await (await page.request.get(`${dataPath}?parent=${item.id}`, { headers })).json()
    expect(children.items, "Refusing to delete a category containing unexpected children").toEqual([])
    const deleted = await page.request.post(`${dataPath}/delete/${item.id}`, { headers })
    expect(deleted.ok(), `Cannot delete disposable category ${item.id}`).toBeTruthy()
  }
})
