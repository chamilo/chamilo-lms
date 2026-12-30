import { createBdd } from "playwright-bdd"

const { Given } = createBdd()

Given("the activities audit has simulated session navigation rows", async ({ page }) => {
  const row = {
    eventType: "session_qa10a_navigation",
    dataType: "user_id",
    value: "123",
    courseId: 0,
    username: "qa10a_navigation",
    userId: 1,
    date: "2026-01-01 12:00:00",
  }
  // Stub only the listing response; no fixture writes or navigation to fake session IDs.
  await page.route(/\/admin\/activities-audit-data(?:\?|$)/, async (route) => {
    await route.fulfill({
      json: {
        items: [
          { ...row, id: 1, sessionId: 900001, modernOverview: true },
          { ...row, id: 2, sessionId: 900002, modernOverview: false },
          { ...row, id: 3, sessionId: 0, modernOverview: false },
        ],
        total: 3,
        hideIp: true,
        searchValues: false,
        restricted: false,
        timezone: "UTC",
      },
    })
  })
})
