import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given } = createBdd()

// The administrative session pages need one editable session with a course and a learner, and a
// fresh install has none. These steps create it through the endpoints of the Vue pages and remove it
// again, so each feature leaves the platform as it found it.
const title = "PW disposable session"
const context = "cid=0&sid=0&gid=0"
const headers = { Accept: "application/json", "Sec-Fetch-Site": "same-origin" }

async function removeSessions(page: Page) {
  const list = await page.request.get(
    `/admin/session-list-data?${context}&listType=all&keyword=${encodeURIComponent(title)}`,
    { headers },
  )
  expect(list.ok()).toBeTruthy()
  const ids: number[] = (await list.json()).items
    .filter((item: { title: string }) => item.title === title)
    .map((item: { id: number }) => item.id)
  for (const id of ids) {
    const response = await page.request.post(`/admin/session-list-data-action?${context}`, {
      form: { action: "delete", "sessionIds[]": String(id) },
      headers,
    })
    expect(response.ok()).toBeTruthy()
  }
}

async function enroll(page: Page, sessionId: number, kind: "courses" | "users", search: string, match: string) {
  const path = `/admin/session-enrollment-data/${sessionId}/${kind}?${context}`
  const found = await page.request.get(`${path}&q=${search}`, { headers })
  expect(found.ok()).toBeTruthy()
  const item = (await found.json()).items.find((entry: { label: string }) => entry.label.includes(match))
  expect(item, `"${match}" is required to fill the disposable session`).toBeTruthy()
  const saved = await page.request.post(path, { data: { ids: [item.id] }, headers })
  expect(saved.ok()).toBeTruthy()
}

Given("a disposable administrative session exists", async ({ page }) => {
  // A previous failed run may have left one behind.
  await removeSessions(page)
  const created = await page.request.post(`/admin/session-add-action?${context}`, {
    multipart: { title, access_mode: "duration", duration: "30", status: "1", session_visibility: "1" },
    headers,
  })
  expect(created.ok()).toBeTruthy()
  const id = (await created.json()).id
  await enroll(page, id, "courses", "TEMP", "(TEMP)")
  await enroll(page, id, "users", "acostea", "(acostea)")
})

Given("the disposable administrative session is removed", async ({ page }) => {
  await removeSessions(page)
})
