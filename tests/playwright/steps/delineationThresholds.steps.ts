import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then } = createBdd()

// A delineation question needs a hotspot image and a drawn polygon, which cannot be produced by clicking in a test:
// the editor API (the one the Vue question editor posts to) creates it from the logged-in browser session.
const PIXEL_PNG = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
const headers = (page: import("@playwright/test").Page) => {
  const origin = new URL(page.url() === "about:blank" ? process.env.BASE_URL || "http://localhost" : page.url()).origin
  return { Accept: "application/json", Origin: origin, "Sec-Fetch-Site": "same-origin" }
}

const created: Record<string, { cid: number; exerciseId: number; questionId: number; nodeId: number }> = {}

When(
  "I create the test {string} with the delineation question {string} in the course {string}",
  async ({ page, request }, testTitle: string, questionTitle: string, courseCode: string) => {
    const base = process.env.BASE_URL || ""
    const courses = await page.request.get(`${base}/api/courses?code=${courseCode}`, { headers: headers(page) })
    expect(courses.ok(), "course lookup").toBeTruthy()
    const course = (await courses.json()).find((c: { code: string }) => c.code === courseCode)
    expect(course, `course ${courseCode}`).toBeTruthy()
    const cid = course.id as number

    const config = await page.request.post(`${base}/api/exercise/configuration?cid=${cid}&sid=0`, {
      headers: headers(page),
      data: { mode: "create", title: testTitle, type: 2, feedbackType: 1 },
    })
    expect(config.ok(), "test creation").toBeTruthy()
    const exerciseId = (await config.json()).exerciseId as number

    const question = await page.request.post(`${base}/api/exercise/questions/${exerciseId}/editor?cid=${cid}&sid=0`, {
      headers: headers(page),
      data: {
        type: 8,
        title: questionTitle,
        description: "",
        hotspotImageData: PIXEL_PNG,
        hotspotImageName: "pixel.png",
        hotspotImageMimeType: "image/png",
        hotspotItems: [
          {
            answer: "delineation",
            comment: "",
            score: 10,
            position: 1,
            hotspotType: "delineation",
            coordinates: "10;10|90;20|80;90|20;80",
            minOverlap: 60,
            maxExcess: 20,
            maxMissing: 30,
          },
        ],
      },
    })
    expect(question.ok(), "question creation").toBeTruthy()
    created[testTitle] = { cid, exerciseId, questionId: (await question.json()).questionId, nodeId: 0 }
  },
)

When("I open the questions list of the test {string}", async ({ page }, testTitle: string) => {
  const t = created[testTitle]
  expect(t, `test ${testTitle} was created`).toBeTruthy()
  await page.goto(`/resources/exercise/1/${t.exerciseId}/questions?cid=${t.cid}&sid=0&gid=0`)
  await expect(page.getByText("Click to preview").first()).toBeVisible({ timeout: 30000 })
})

When("I open the answers form of the question of the test {string}", async ({ page }, testTitle: string) => {
  const t = created[testTitle]
  expect(t, `test ${testTitle} was created`).toBeTruthy()
  await page.goto(
    `/main/exercise/admin.php?cid=${t.cid}&sid=0&gid=0&exerciseId=${t.exerciseId}&hotspotadmin=${t.questionId}`,
  )
  await expect(page.locator("select[name='threadhold1[1]']")).toBeVisible({ timeout: 30000 })
})

When(
  "I choose the thresholds {string}, {string} and {string} and save the answers form",
  async ({ page }, overlap: string, excess: string, missing: string) => {
    await page.locator("select[name='threadhold1[1]']").selectOption(overlap)
    await page.locator("select[name='threadhold2[1]']").selectOption(excess)
    await page.locator("select[name='threadhold3[1]']").selectOption(missing)
    // Wait for the POST itself: "domcontentloaded" resolves at once on the page that is still showing, so the next
    // step could navigate away and abort the submission before the thresholds are stored.
    const saved = page.waitForResponse(
      (r) => r.request().method() === "POST" && r.url().includes("/main/exercise/admin.php"),
    )
    await page.locator("button[name='submitAnswers']").click()
    await saved
    await page.waitForLoadState("domcontentloaded")
  },
)

Then(
  "the thresholds of the answers form should be {string}, {string} and {string}",
  async ({ page }, overlap: string, excess: string, missing: string) => {
    await expect(page.locator("select[name='threadhold1[1]']")).toHaveValue(overlap)
    await expect(page.locator("select[name='threadhold2[1]']")).toHaveValue(excess)
    await expect(page.locator("select[name='threadhold3[1]']")).toHaveValue(missing)
  },
)

Then(
  "the questions list of the test {string} should say that the thresholds are missing",
  async ({ page }, testTitle: string) => {
    const t = created[testTitle]
    expect(t, `test ${testTitle} was created`).toBeTruthy()
    await page.goto(`/resources/exercise/1/${t.exerciseId}/questions?cid=${t.cid}&sid=0&gid=0`)
    await expect(page.getByText("Click to preview").first()).toBeVisible({ timeout: 30000 })
    await expect(page.locator("[data-test='delineation-thresholds-warning']")).toHaveText(
      "Thresholds need to be set for the question validation to work.",
    )
  },
)

Then(
  "the questions list of the test {string} should not warn about thresholds",
  async ({ page }, testTitle: string) => {
    const t = created[testTitle]
    expect(t, `test ${testTitle} was created`).toBeTruthy()
    await page.goto(`/resources/exercise/1/${t.exerciseId}/questions?cid=${t.cid}&sid=0&gid=0`)
    await expect(page.getByText("Click to preview").first()).toBeVisible({ timeout: 30000 })
    await expect(page.locator("[data-test='delineation-thresholds-warning']")).toHaveCount(0)
  },
)

Then("the questions list API of the test {string} should be refused", async ({ page }, testTitle: string) => {
  const t = created[testTitle]
  expect(t, `test ${testTitle} was created`).toBeTruthy()
  const response = await page.request.get(
    `${process.env.BASE_URL || ""}/api/exercise/questions/${t.exerciseId}?cid=${t.cid}&sid=0`,
    { headers: headers(page) },
  )
  expect([401, 403]).toContain(response.status())
})
