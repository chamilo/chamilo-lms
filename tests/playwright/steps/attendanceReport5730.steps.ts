import { readFile } from "node:fs/promises"
import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()
const sameOrigin = { "sec-fetch-site": "same-origin", Accept: "application/ld+json" }
const fixtures = new WeakMap<Page, { courseId: number; nodeId: number; attendanceId: number; title: string }>()

function fixture(page: Page) {
  const data = fixtures.get(page)
  if (!data) throw new Error("The isolated attendance report fixture has not been created")
  return data
}

const reportButton = (page: Page, action: string) => page.locator(`button[name="attendance-${action}"]`)

Given("I create an isolated attendance report course", async ({ page }) => {
  const code = `ATT5730${Date.now()}`
  const created = await page.request.post("/course/create", {
    headers: sameOrigin,
    data: { name: code, code, language: "en_US", fillDemoContent: false },
  })
  expect(created.ok(), await created.text()).toBeTruthy()
  const result = await created.json()
  expect(result.success).toBe(true)
  const courseId = Number(result.courseId)
  expect(courseId).toBeGreaterThan(0)

  for (const [username, status] of [
    ["mmosquera", 1],
    ["acostea", 5],
  ] as const) {
    const lookup = await page.request.get(`/api/users?username=${encodeURIComponent(username)}`, {
      headers: sameOrigin,
    })
    expect(lookup.ok(), await lookup.text()).toBeTruthy()
    const users = await lookup.json()
    const members = users["hydra:member"] ?? users.member ?? []
    const user = members.find((item: { username: string; id: number }) => item.username === username)
    expect(user, `Missing test user ${username}`).toBeTruthy()
    const response = await page.request.post("/api/course_rel_users", {
      headers: sameOrigin,
      data: { user: `/api/users/${user.id}`, course: `/api/courses/${courseId}`, relationType: 0, status },
    })
    expect(response.status(), await response.text()).toBe(201)
  }

  await page.goto(`/main/attendance/index.php?cid=${courseId}&sid=0&gid=0`)
  await expect(page).toHaveURL(/\/resources\/attendance\/\d+\/?\?/)
  const nodeId = Number(new URL(page.url()).pathname.match(/\/resources\/attendance\/(\d+)/)?.[1])
  expect(nodeId).toBeGreaterThan(0)
  const title = `Attendance report ${code}`
  const attendance = await page.request.post(`/api/attendances?cid=${courseId}&sid=0&gid=0`, {
    headers: sameOrigin,
    data: {
      title,
      description: "Isolated attendance report regression",
      cid: String(courseId),
      sid: null,
      parentResourceNodeId: nodeId,
      resourceLinkList: [{ visibility: 2 }],
      addToGradebook: false,
      attendanceQualifyTitle: "",
      attendanceWeight: 0,
      requireUnique: false,
    },
  })
  expect(attendance.status(), await attendance.text()).toBe(201)
  const attendanceId = Number((await attendance.json()).iid)
  expect(attendanceId).toBeGreaterThan(0)
  fixtures.set(page, { courseId, nodeId, attendanceId, title })
})

Given("I open the isolated attendance report", async ({ page }) => {
  const { courseId, nodeId, title } = fixture(page)
  await page.goto(`/resources/attendance/${nodeId}/?cid=${courseId}&sid=0&gid=0`)
  await page.getByRole("link", { name: title, exact: true }).click()
  await expect(reportButton(page, "back")).toBeVisible()
  await page.reload()
  await expect(reportButton(page, "back")).toBeVisible()
})

When("I download the attendance PDF with a pending request", async ({ page }) => {
  const { attendanceId } = fixture(page)
  const pattern = `**/attendance/${attendanceId}/export/pdf*`
  let release: () => void = () => {}
  const gate = new Promise<void>((resolve) => {
    release = resolve
  })
  await page.route(pattern, async (route) => {
    await gate
    await route.continue()
  })
  const download = page.waitForEvent("download")
  try {
    await expect(reportButton(page, "pdf")).toBeEnabled()
    await reportButton(page, "pdf").click()
    await expect(page.locator('[role="status"]').filter({ hasText: "Export to PDF" })).toBeVisible()
    await expect(reportButton(page, "pdf")).toBeDisabled()
    await expect(reportButton(page, "xls")).toBeDisabled()
    await expect(reportButton(page, "qr")).toBeDisabled()
  } finally {
    release()
  }
  const file = await download
  expect(file.suggestedFilename()).toBe(`attendance-${attendanceId}.pdf`)
  const filePath = await file.path()
  expect(filePath).not.toBeNull()
  if (!filePath) throw new Error("Missing downloaded PDF")
  expect((await readFile(filePath)).subarray(0, 5).toString()).toBe("%PDF-")
  await page.unroute(pattern)
  await expect(reportButton(page, "pdf")).toBeEnabled()
})

When("the attendance PDF request fails", async ({ page }) => {
  const pattern = `**/attendance/${fixture(page).attendanceId}/export/pdf*`
  await page.route(pattern, (route) => route.fulfill({ status: 500, body: "Test export failure" }))
  await reportButton(page, "pdf").click()
  await expect(page.getByText("Error exporting to PDF", { exact: true })).toBeVisible()
  await expect(reportButton(page, "pdf")).toBeEnabled()
  await expect(reportButton(page, "xls")).toBeEnabled()
  await page.unroute(pattern)
})

When("I download the attendance spreadsheet", async ({ page }) => {
  const download = page.waitForEvent("download")
  await reportButton(page, "xls").click()
  expect((await download).suggestedFilename()).toBe(`attendance-${fixture(page).attendanceId}.xls`)
  await expect(reportButton(page, "xls")).toBeEnabled()
})

When("I generate the attendance QR code", async ({ page }) => {
  await reportButton(page, "qr").click()
  const dialog = page.getByRole("dialog")
  await expect(dialog.locator('img[src^="blob:"]')).toBeVisible()
  await page.keyboard.press("Escape")
  await expect(dialog).not.toBeVisible()
})

Then("attendance export actions are unavailable to the learner", async ({ page }) => {
  for (const action of ["pdf", "xls", "qr"]) {
    await expect(reportButton(page, action)).toHaveCount(0)
  }
})

Then("I can return to the isolated attendance list", async ({ page }) => {
  const { nodeId, title } = fixture(page)
  await reportButton(page, "back").click()
  await expect(page).toHaveURL(new RegExp(`/resources/attendance/${nodeId}/?(?:\\?|$)`))
  await expect(page.getByRole("link", { name: title, exact: true })).toBeVisible()
})

Then("I remove the isolated attendance report course", async ({ page }) => {
  const { courseId, attendanceId } = fixture(page)
  const attendance = await page.request.delete(`/api/attendances/${attendanceId}?cid=${courseId}`, {
    headers: sameOrigin,
  })
  expect(attendance.status(), await attendance.text()).toBe(204)
  const course = await page.request.delete(`/api/courses/${courseId}`, { headers: sameOrigin })
  expect(course.status(), await course.text()).toBe(204)
  fixtures.delete(page)
})
