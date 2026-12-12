import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()
const fixtures = new WeakMap<Page, { username: string; id: number; firstName: string; lastName: string }>()
const headers = { "Sec-Fetch-Site": "same-origin", Accept: "application/json" }
const newPhone = "123456789"

Given("I create an isolated account for the user update import", async ({ page }) => {
  const username = `qaupdate${Date.now()}${Math.random().toString(36).slice(2, 6)}`
  const firstName = "Update"
  const lastName = "Fixture"
  const content = `UserName,LastName,FirstName,Email,Status,Active\n${username},${lastName},${firstName},${username}@example.org,user,1\n`
  const start = await page.request.post("/admin/user-import-data", {
    headers,
    multipart: {
      import_file: { name: `${username}.csv`, mimeType: "text/csv", buffer: Buffer.from(content) },
      file_type: "csv",
      sendMail: "0",
      check_unique_email: "1",
      resume_import: "0",
    },
  })
  expect(start.ok(), await start.text()).toBeTruthy()
  const { job } = await start.json()
  const processed = await page.request.post("/admin/user-import-process", {
    headers,
    form: { jobId: job.id, cursor: "0" },
  })
  expect(processed.ok(), await processed.text()).toBeTruthy()
  const result = (await processed.json()).job
  expect(result.created).toBe(1)
  expect(result.complete).toBe(true)
  const id = Number(result.results[0].userId)
  expect(id).toBeGreaterThan(0)
  fixtures.set(page, { username: result.results[0].username, id, firstName, lastName })
  const dismissed = await page.request.post("/admin/user-import-dismiss", { headers, form: { jobId: job.id } })
  expect(dismissed.ok()).toBeTruthy()
})

Then("the modern user update import page is displayed", async ({ page }) => {
  await expect(page).toHaveURL(/\/admin\/user-update-import(?:[?#]|$)/)
  await expect(page.locator('input[name="import_file"]')).toBeVisible()
  await expect(page.getByTestId("user-update-import-results")).not.toBeVisible()
})

When("I submit a user update import fixture {string}", async ({ page }, kind: string) => {
  const fixture = fixtures.get(page)
  expect(fixture).toBeDefined()
  if (!fixture) throw new Error("Missing update fixture")
  const format = kind === "xml" ? "xml" : "csv"
  const separator = kind === "semicolon" ? ";" : ","
  let content = `UserName${separator}PhoneNumber\n${fixture.username}${separator}${newPhone}\n`
  if (kind === "xml") {
    content = `<Contacts><Contact><UserName>${fixture.username}</UserName><PhoneNumber>${newPhone}</PhoneNumber></Contact><Contact><UserName>${fixture.username}_missing</UserName><PhoneNumber>999</PhoneNumber></Contact></Contacts>`
  }
  if (kind === "resume") {
    await page.locator('input[name="resume_import"]').check()
    content = `UserName,PhoneNumber\n${Array.from({ length: 50 }, (_, index) => `${fixture.username}_missing${index},999\n`).join("")}${fixture.username},${newPhone}\n`
  }
  await page.locator(`input[name="file_type"][value="${format}"]`).check()
  await page.locator('input[name="sendMail"][value="0"]').check()
  await page.locator('input[name="import_file"]').setInputFiles({
    name: `update.${format}`,
    mimeType: format === "xml" ? "text/xml" : "text/csv",
    buffer: Buffer.from(content),
  })
  await page.locator('[name="update_users"]').click()
})

When("I pause and reload the user update import", async ({ page }) => {
  await expect(page.getByTestId("user-update-import-progress")).toHaveText("50 / 51", { timeout: 60000 })
  await expect(page.locator('[name="import_results_close"]')).toBeDisabled()
  await page.locator('[name="import_pause"]').click()
  await expect(page.getByTestId("user-update-import-results")).toHaveAttribute("data-state", "paused")
  await page.locator('[name="import_results_close"]').click()
  await page.reload()
  await expect(page.getByTestId("user-update-import-results")).not.toBeVisible()
  await page.locator('[name="import_results"]').click()
  await expect(page.getByTestId("user-update-import-progress")).toHaveText("50 / 51")
  await page.locator('[name="import_continue"]').click()
})

Then(
  "the user update import finishes with {int} updated account and {int} errors",
  async ({ page }, updated: number, errors: number) => {
    await expect(page.getByTestId("user-update-import-complete")).toBeVisible({ timeout: 60000 })
    const response = await page.request.get("/admin/user-update-import-data", { headers })
    expect(response.ok()).toBeTruthy()
    const { job } = await response.json()
    expect(job.complete).toBe(true)
    expect(job.updated).toBe(updated)
    expect(job.results.filter((row: { status: string }) => row.status === "error")).toHaveLength(errors)
    await expect(page.getByTestId("user-update-import-errors")).toHaveText(String(errors))
    await expect(page.getByTestId("user-update-import-progress")).toHaveText(`${job.total} / ${job.total}`)
  },
)

Then("the isolated account has the updated phone number", async ({ page }) => {
  const fixture = fixtures.get(page)
  if (!fixture) throw new Error("Missing update fixture")
  const response = await page.request.get(`/admin/user-edit-data?user_id=${fixture.id}`, { headers })
  expect(response.ok()).toBeTruthy()
  const { user } = await response.json()
  expect(user.id).toBe(fixture.id)
  expect(user.firstname).toBe(fixture.firstName)
  expect(user.lastname).toBe(fixture.lastName)
  expect(user.username).toBe(fixture.username)
  expect(user.phone).toBe(newPhone)
})

Then("the user update results are cleared when closed", async ({ page }) => {
  await page.locator('[name="import_results_close"]').click()
  await expect(page.getByTestId("user-update-import-results")).not.toBeVisible()
  await expect(page.locator('[name="import_results"]')).toHaveCount(0)
  await page.reload()
  await expect(page.locator('input[name="import_file"]')).toBeEnabled()
  await expect(page.locator('[name="import_results"]')).toHaveCount(0)
  const response = await page.request.get("/admin/user-update-import-data", { headers })
  expect((await response.json()).job).toBeNull()
})

Then("the administrative user update import API denies access", async ({ page }) => {
  for (const [method, path] of [
    ["GET", "data"],
    ["POST", "data"],
    ["POST", "process"],
    ["POST", "cancel"],
    ["POST", "dismiss"],
  ]) {
    const response = await page.request.fetch(`/admin/user-update-import-${path}`, { method, headers, maxRedirects: 0 })
    expect([302, 303, 401, 403]).toContain(response.status())
  }
})
