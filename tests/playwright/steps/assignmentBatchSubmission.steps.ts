import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()
const requests = new WeakMap<Page, string[]>()

Given("I open the GH2924 assignment upload page with multiple files enabled", async ({ page }) => {
  const assignmentId = 9982924
  requests.set(page, [])
  await page.route(`**/api/c_student_publications/${assignmentId}*`, (route) =>
    route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({
        iid: assignmentId,
        title: "Batch upload test assignment",
        extensions: "txt",
        allowTextAssignment: 2,
        assignment: { allowMultipleFiles: true, maxSubmissions: 3 },
      }),
    }),
  )
  await page.route("**/api/c_student_publications/upload?*", async (route) => {
    requests.get(page)?.push(route.request().postData() ?? "")
    await route.fulfill({ status: 201, contentType: "application/json", body: JSON.stringify({ iid: 9982925 }) })
  })
  await page
    .locator("a.course-tool__title")
    .filter({ hasText: /^\s*Assignments\s*$/ })
    .first()
    .click()
  await expect(page).toHaveURL(/\/resources\/assignment\/\d+/)
  const url = new URL(page.url())
  url.pathname = `${url.pathname.replace(/\/$/, "")}/${assignmentId}/submit`
  url.searchParams.set("allowFile", "1")
  url.searchParams.set("allowText", "0")
  await page.goto(url.pathname + url.search)
  await expect(page.getByText("Batch upload test assignment", { exact: false })).toBeVisible()
  await expect(page.locator("input[type=file]").first()).toBeAttached()
})

When("I select two GH2924 assignment files", async ({ page }) => {
  await page
    .locator("input[type=file]")
    .first()
    .setInputFiles([
      { name: "first.txt", mimeType: "text/plain", buffer: Buffer.from("First file") },
      { name: "second.txt", mimeType: "text/plain", buffer: Buffer.from("Second file") },
    ])
  await expect(page.getByText("first.txt", { exact: true })).toBeVisible()
  await expect(page.getByText("second.txt", { exact: true })).toBeVisible()
})

Then("no GH2924 submission request has been sent yet", async ({ page }) => {
  expect(requests.get(page)).toHaveLength(0)
})

When("I submit the GH2924 assignment files", async ({ page }) => {
  await page.getByRole("button", { name: "Submit", exact: true }).click()
})

Then("one GH2924 request contains both files", async ({ page }) => {
  await expect.poll(() => requests.get(page)?.length).toBe(1)
  const body = requests.get(page)?.[0] ?? ""
  expect(body).toContain('name="uploadFiles[]"; filename="first.txt"')
  expect(body).toContain('name="uploadFiles[]"; filename="second.txt"')
  expect(body).toContain('name="uploadCount"')
})
