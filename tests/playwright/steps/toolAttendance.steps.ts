import { expect, type Locator, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()

// The attendance tool lives in the SPA at /resources/attendance/<node>/. The legacy
// /main/attendance/index.php entry point only redirects there (upstream aa3e5cc61ea), so
// every scenario enters through it: that also pins the redirect itself.
const TEMP_COURSE_ID = 3

const listHeading = (page: Page) => page.getByRole("heading", { name: "Attendance", exact: true })
const addButton = (page: Page) => page.locator('button[name="add-attendance"]')

// A row is located through its title link, never by position: the list is shared with whatever
// else the TEMP course holds.
const row = (page: Page, title: string): Locator =>
  page.locator("tr", { has: page.getByRole("link", { name: title, exact: true }) })

async function openList(page: Page) {
  await page.goto(`/main/attendance/index.php?cid=${TEMP_COURSE_ID}&sid=0&gid=0`)
  await expect(page).toHaveURL(/\/resources\/attendance\/\d+\/?\?/)
  await expect(listHeading(page)).toBeVisible()
  // The table renders a loading skeleton first; "No data available" or a row means it settled.
  await expect(page.locator('[aria-busy="true"]')).toHaveCount(0)
}

const sameOrigin = { "sec-fetch-site": "same-origin", Accept: "application/ld+json" }

// A run that failed half way leaves its attendance behind, and the next run would then match two
// rows with the same title. Titles of this feature all start with "Attendance test".
Given("no attendance is left over from an earlier run", async ({ page }) => {
  await openList(page)
  const nodeId = new URL(page.url()).pathname.match(/\/resources\/attendance\/(\d+)/)?.[1]
  const list = await page.request.get(
    `/api/attendances?resourceNode.parent=${nodeId}&active=1&cid=${TEMP_COURSE_ID}&sid=0&gid=0&itemsPerPage=100`,
    { headers: sameOrigin },
  )
  expect(list.ok(), await list.text()).toBeTruthy()
  const body = await list.json()
  for (const item of body["hydra:member"] ?? body.member ?? []) {
    if (String(item.title).startsWith("Attendance test")) {
      const removed = await page.request.delete(`/api/attendances/${item.iid}?cid=${TEMP_COURSE_ID}`, {
        headers: sameOrigin,
      })
      expect(removed.status(), await removed.text()).toBe(204)
    }
  }
})

Given("I open the attendance list of the TEMP course", async ({ page }) => {
  await openList(page)
})

When("I create the attendance {string} with description {string}", async ({ page }, title: string, description: string) => {
  await addButton(page).click()
  // Unique to the create page: the title field. Router navigation fires no load event.
  const titleInput = page.locator('input[name="title"]')
  await expect(titleInput).toBeVisible()
  await titleInput.fill(title)
  await page.waitForFunction(() => Boolean((window as any).tinymce?.get("attendance_description")))
  await page.evaluate((value) => {
    const editor = (window as any).tinymce.get("attendance_description")
    editor.setContent(value)
    editor.fire("change")
  }, description)
  await page.getByRole("button", { name: "Save" }).click()
})

Then("I am asked to add the first date of the attendance {string}", async ({ page }, title: string) => {
  await expect(page.getByRole("heading", { name: "Add attendance date" })).toBeVisible()
  await expect(page.locator("strong", { hasText: title })).toBeVisible()
})

Then("I go back to the attendance list", async ({ page }) => {
  await openList(page)
})

Then("the attendance list shows {string}", async ({ page }, title: string) => {
  await expect(row(page, title)).toBeVisible()
})

Then("the attendance list does not show {string}", async ({ page }, title: string) => {
  await expect(page.getByRole("link", { name: title, exact: true })).toHaveCount(0)
})

Then("the attendance {string} has the description {string}", async ({ page }, title: string, description: string) => {
  await expect(row(page, title)).toContainText(description)
})

When("I open the attendance {string}", async ({ page }, title: string) => {
  await page.getByRole("link", { name: title, exact: true }).click()
  // Unique to the sheet page: its Go back button and the attendance title.
  await expect(page.locator('button[name="attendance-back"]')).toBeVisible()
  await expect(page.getByRole("heading", { name: title, exact: true })).toBeVisible()
})

When("I edit the attendance {string} to {string} with description {string}", async ({ page }, title: string, newTitle: string, description: string) => {
  await row(page, title).getByRole("button", { name: "Edit", exact: true }).click()
  await expect(page.getByRole("heading", { name: "Edit attendance" })).toBeVisible()
  const titleInput = page.locator('input[name="title"]')
  // The form is filled once the fetch resolves: assert the loaded value before overwriting it,
  // otherwise the late response overwrites what is typed and the original data is saved.
  await expect(titleInput).toHaveValue(title)
  await titleInput.fill(newTitle)
  await page.waitForFunction(() => Boolean((window as any).tinymce?.get("attendance_description")))
  await page.evaluate((value) => {
    const editor = (window as any).tinymce.get("attendance_description")
    editor.setContent(value)
    editor.fire("change")
  }, description)
  await page.getByRole("button", { name: "Save" }).click()
  await expect(page.getByRole("heading", { name: "Attendance", exact: true })).toBeVisible()
  await expect(page.locator('button[name="add-attendance"]')).toBeVisible()
})

When("I delete the attendance {string}", async ({ page }, title: string) => {
  await row(page, title).getByRole("button", { name: "Delete", exact: true }).click()
  const dialog = page.getByRole("dialog")
  await expect(dialog).toContainText(title)
  await dialog.getByRole("button", { name: "Yes" }).click()
  await expect(dialog).toHaveCount(0)
})

When("I hide the attendance {string}", async ({ page }, title: string) => {
  await row(page, title).getByRole("button", { name: "Visible", exact: true }).click()
  await expect(row(page, title).getByRole("button", { name: "Hidden", exact: true })).toBeVisible()
})

Then("attendance management actions are unavailable", async ({ page }) => {
  await expect(addButton(page)).toHaveCount(0)
  for (const label of ["Edit", "Delete"]) {
    await expect(page.getByRole("button", { name: label, exact: true })).toHaveCount(0)
  }
})

Then("the write API refuses an attendance created by this user", async ({ page }) => {
  // A learner has no UI for it, so the denial is checked where it is enforced: CAttendance's
  // write security.
  const nodeId = Number(new URL(page.url()).pathname.match(/\/resources\/attendance\/(\d+)/)?.[1])
  expect(nodeId).toBeGreaterThan(0)
  const response = await page.request.post(`/api/attendances?cid=${TEMP_COURSE_ID}&sid=0&gid=0`, {
    headers: { "sec-fetch-site": "same-origin", Accept: "application/ld+json" },
    data: {
      title: `Learner attempt ${Date.now()}`,
      description: "",
      cid: String(TEMP_COURSE_ID),
      sid: null,
      parentResourceNodeId: nodeId,
      resourceLinkList: [{ visibility: 2 }],
      addToGradebook: false,
      attendanceQualifyTitle: "",
      attendanceWeight: 0,
      requireUnique: false,
    },
  })
  expect([401, 403]).toContain(response.status())
})
