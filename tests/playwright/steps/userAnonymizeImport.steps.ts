import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()
const fixtures = new WeakMap<Page, { username: string; id: number }>()
const headers = { "Sec-Fetch-Site": "same-origin", Accept: "application/json" }
const endpoint = "/admin/user-anonymize-import"

function fixture(page: Page) {
  const value = fixtures.get(page)
  if (!value) throw new Error("Missing isolated anonymization account")
  return value
}

async function currentJob(page: Page) {
  const response = await page.request.get(`${endpoint}-data`, { headers })
  expect(response.ok()).toBeTruthy()
  return (await response.json()).job
}

Given("I create an isolated account for bulk anonymization", async ({ page }) => {
  const username = `qaanonymize${Date.now()}${Math.random().toString(36).slice(2, 6)}`
  const content = `UserName,LastName,FirstName,Email,Status,Active\n${username},Fixture,Anonymize,${username}@example.org,user,1\n`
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
  expect(start.ok()).toBeTruthy()
  const { job } = await start.json()
  const processed = await page.request.post("/admin/user-import-process", {
    headers,
    form: { jobId: job.id, cursor: "0" },
  })
  expect(processed.ok()).toBeTruthy()
  const result = (await processed.json()).job
  expect(result.created).toBe(1)
  expect(result.complete).toBe(true)
  const id = Number(result.results[0].userId)
  expect(id).toBeGreaterThan(0)
  fixtures.set(page, { username: result.results[0].username, id })
  const dismissed = await page.request.post("/admin/user-import-dismiss", { headers, form: { jobId: job.id } })
  expect(dismissed.ok()).toBeTruthy()
})

Then("the modern bulk anonymization page is displayed", async ({ page }) => {
  await expect(page).toHaveURL(/\/admin\/user-anonymize-import(?:[?#]|$)/)
  await expect(page.locator('input[name="import_file"]')).toBeVisible()
})

When("I upload the synthetic anonymization list", async ({ page }) => {
  const { username } = fixture(page)
  await page.locator('input[name="import_file"]').setInputFiles({
    name: "synthetic-users.txt",
    mimeType: "text/plain",
    buffer: Buffer.from(`${username}\n${username}\n${username}_missing\n`),
  })
  await page.locator('[name="anonymize_preview"]').click()
  await expect(page.getByTestId("user-anonymize-import-preview")).toBeVisible()
})

Then("the isolated anonymization account remains unchanged", async ({ page }) => {
  const { username, id } = fixture(page)
  const response = await page.request.get(`/admin/user-edit-data?user_id=${id}`, { headers })
  expect(response.ok()).toBeTruthy()
  const { user } = await response.json()
  expect(user.id).toBe(id)
  expect(user.username).toBe(username)
})

Then(
  "the anonymization preview excludes duplicates and unknown users without changing the account",
  async ({ page }) => {
    await expect(page.getByTestId("anonymize-eligible")).toHaveText("1")
    await expect(page.getByTestId("anonymize-excluded")).toHaveText("2")
    const job = await currentJob(page)
    expect(job.confirmed).toBe(false)
    expect(job.entries.map((entry: { status: string }) => entry.status)).toEqual(["eligible", "excluded", "excluded"])
    expect(job.entries[0]).not.toHaveProperty("targetId")
    expect(job.entries[0]).not.toHaveProperty("sessionIds")
    const { username, id } = fixture(page)
    const response = await page.request.get(`/admin/user-edit-data?user_id=${id}`, { headers })
    expect(response.ok()).toBeTruthy()
    expect((await response.json()).user.username).toBe(username)
  },
)

Then("the anonymization API rejects execution before confirmation", async ({ page }) => {
  const job = await currentJob(page)
  const process = await page.request.post(`${endpoint}-process`, { headers, form: { jobId: job.id, cursor: "0" } })
  expect(process.status()).toBe(409)
  const stale = await page.request.post(`${endpoint}-confirm`, {
    headers,
    form: { jobId: "invalid", confirmed: "1", anonymize_sessions: "0" },
  })
  expect(stale.status()).toBe(409)
  const tampered = await page.request.post(`${endpoint}-confirm`, {
    headers,
    form: { jobId: job.id, confirmed: "1", anonymize_sessions: "0", userIds: "1" },
  })
  expect(tampered.status()).toBe(400)
  expect((await currentJob(page)).confirmed).toBe(false)
})

When("I confirm the reviewed anonymization", async ({ page }) => {
  await page.locator('[name="anonymize_confirm"]').click()
  const dialog = page.locator(".p-confirmdialog, [role='alertdialog']")
  const accept = dialog.getByRole("button", { name: /^(Yes|Oui)$/i })
  await expect(accept).toBeVisible({ timeout: 10000 })
  await accept.click()
})

Then("the synthetic account is anonymized and results are cleared when closed", async ({ page }) => {
  const { id, username } = fixture(page)
  await expect(page.getByTestId("user-anonymize-import-results")).toHaveAttribute("data-state", "completed", {
    timeout: 60000,
  })
  const job = await currentJob(page)
  expect(job.anonymized).toBe(1)
  expect(job.complete).toBe(true)
  expect(job.results[0].username).toBe(username)
  expect(job.results[0]).not.toHaveProperty("userId")
  const response = await page.request.get(`/admin/user-edit-data?user_id=${id}`, { headers })
  expect(response.ok()).toBeTruthy()
  const { user } = await response.json()
  expect(user.id).toBe(id)
  expect(user.username).not.toBe(username)
  expect(user.username).toMatch(/^anon[0-9a-f]{13}[0-9]\.[0-9]{8}$/)
  expect(JSON.stringify(job)).not.toContain(user.username)
  await page.locator('[name="anonymize_results_close"]').click()
  await expect(page.getByTestId("user-anonymize-import-results")).not.toBeVisible()
  await page.reload()
  await expect(page.locator('input[name="import_file"]')).toBeEnabled()
  expect(await currentJob(page)).toBeNull()
})

When("I discard the anonymization preview", async ({ page }) => {
  await page.locator('[name="anonymize_discard"]').click()
  await expect(page.locator('input[name="import_file"]')).toBeEnabled()
  expect(await currentJob(page)).toBeNull()
})

Then("the administrative anonymization API denies access", async ({ page }) => {
  for (const [method, path] of [
    ["GET", "data"],
    ["POST", "data"],
    ["POST", "confirm"],
    ["POST", "process"],
    ["POST", "cancel"],
    ["POST", "dismiss"],
  ]) {
    const response = await page.request.fetch(`${endpoint}-${path}`, { method, headers, maxRedirects: 0 })
    expect([302, 303, 401, 403]).toContain(response.status())
  }
})
