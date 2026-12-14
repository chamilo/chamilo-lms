import { randomBytes } from "node:crypto"
import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then, After } = createBdd()
const courses = new WeakMap<Page, { id: number; title: string; code: string }>()
const headers = { "Sec-Fetch-Site": "same-origin", Accept: "application/json" }

When("I open a new synthetic course in the administrative editor", async ({ page }) => {
  const optionsResponse = await page.request.get("/admin/course-add-data", { headers })
  expect(optionsResponse.ok()).toBeTruthy()
  const options = await optionsResponse.json()
  const code = `QA02A2${randomBytes(4).toString("hex").toUpperCase()}`
  const title = `QA administrative editor ${code}`
  const payload: Record<string, string> = {
    title,
    visual_code: code,
    course_language: options.defaultLanguage,
    visibility: "1",
    subscribe: "0",
    unsubscribe: "1",
    disk_quota: "320",
    exemplary_content: "0",
  }
  if (options.categories.length) payload["course_categories[]"] = String(options.categories[0].value)
  const created = await page.request.post("/admin/course-add-action?cid=0&sid=0&gid=0", { headers, form: payload })
  expect(created.status(), "Synthetic course creation must succeed").toBe(201)
  const { courseId: id, code: createdCode } = await created.json()
  expect(Number.isInteger(id) && id > 0).toBeTruthy()
  expect(typeof createdCode).toBe("string")
  courses.set(page, { id, title, code: createdCode })
  await page.goto(`/admin/course-list?keyword=${encodeURIComponent(createdCode)}`)
  await expect(page.locator('a[href="/admin/course-add"]:visible').first()).toBeVisible()
  const editLink = page.locator(`a[href="/admin/course-edit/${id}"]`)
  await expect(editLink).toBeVisible()
  await editLink.click()
  await expect(page).toHaveURL(new RegExp(`/admin/course-edit/${id}(?:[?#]|$)`))
  await expect(page.locator('input[name="title"]')).toHaveValue(title)
})

Then("the administrative editor preserves other fields when I edit the title", async ({ page }) => {
  const created = courses.get(page)!
  expect(created).toBeDefined()
  const before = await (await page.request.get(`/admin/course-edit-data/${created.id}`, { headers })).json()
  const title = `${created.title} updated`
  await page.locator('input[name="title"]').fill(title)
  const form = page.locator("form").filter({ has: page.locator('input[name="title"]') })
  const [response] = await Promise.all([
    page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === `/admin/course-edit-action/${created.id}` &&
        response.request().method() === "POST",
    ),
    form.locator('button[type="submit"]').click(),
  ])
  expect(response.status()).toBe(200)
  expect(response.request().postDataJSON().changes).toEqual({ title })
  const after = await (await page.request.get(`/admin/course-edit-data/${created.id}`, { headers })).json()
  expect(after.course).toEqual({ ...before.course, title })
  expect(after.code).toBe(before.code)
  expect(after.pictureRevision).toEqual(before.pictureRevision)
  expect(after.selectedGroups).toEqual(before.selectedGroups)
})

Then("the administrative editor rejects a stale title change", async ({ page }) => {
  const created = courses.get(page)!
  const endpoint = `/admin/course-edit-action/${created.id}`
  const dataEndpoint = `/admin/course-edit-data/${created.id}`
  const before = await (await page.request.get(dataEndpoint, { headers })).json()
  const titleInput = page.locator('input[name="title"]')
  await expect(titleInput).toHaveValue(before.course.title)
  const newerTitle = `${created.title} concurrent update`
  const concurrent = await page.request.post(endpoint, {
    headers,
    data: { changes: { title: newerTitle }, original: { title: before.course.title } },
  })
  expect(concurrent.status()).toBe(200)
  await titleInput.fill(`${created.title} stale update`)
  const form = page.locator("form").filter({ has: titleInput })
  const [response] = await Promise.all([
    page.waitForResponse(
      (response) => new URL(response.url()).pathname === endpoint && response.request().method() === "POST",
    ),
    form.locator('button[type="submit"]').click(),
  ])
  expect(response.status()).toBe(409)
  const after = await (await page.request.get(dataEndpoint, { headers })).json()
  expect(after.course).toEqual({ ...before.course, title: newerTitle })
  await page.reload()
  await expect(titleInput).toHaveValue(newerTitle)
})

Then("the administrative course information opens from the editor and course list", async ({ page }) => {
  const created = courses.get(page)!
  const path = `/admin/course-information/${created.id}`
  const title = `${created.title} concurrent update (${created.code})`
  const checkInformation = async () => {
    await expect(page).toHaveURL(new RegExp(`${path}(?:[?#]|$)`))
    await expect(page.getByRole("heading", { name: title, exact: true })).toBeVisible()
    await expect(page.locator(`a[href^="/course/${created.id}/home"]`)).toBeVisible()
  }
  await page.locator(`a[href="${path}"]`).click()
  await checkInformation()
  await page.goto(`/admin/course-list?keyword=${encodeURIComponent(created.code)}`)
  await page.locator(`a[href="${path}"]`).click()
  await checkInformation()
  await page.reload()
  await checkInformation()
})

After({ tags: "@admin-course-edit" }, async ({ page }) => {
  const created = courses.get(page)
  if (!created) return
  // Only delete the synthetic course created by this scenario, never a seeded course.
  const endpoint = `/admin/course-edit-data/${created.id}`
  const existing = await page.request.get(endpoint, { headers })
  if (existing.status() === 404) return
  expect(existing.ok(), `Cannot verify disposable course ${created.id} before cleanup`).toBeTruthy()
  const data = await existing.json()
  expect(data.id).toBe(created.id)
  expect(data.code).toBe(created.code)
  expect(data.course.title.startsWith(created.title)).toBeTruthy()
  expect(data.shared).toBe(false)
  const deleted = await page.request.post("/admin/course-list-action", {
    headers,
    form: { action: "delete_course", course_id: String(created.id) },
    maxRedirects: 0,
  })
  expect(deleted.status()).toBe(302)
  const after = await page.request.get(endpoint, { headers })
  expect(after.status(), `Disposable course ${created.id} must no longer be accessible`).toBe(404)
  courses.delete(page)
})
