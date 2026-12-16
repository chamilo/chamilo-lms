import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("the Open Badges administration API should deny access", async ({ page }) => {
  const response = await page.request.get("/admin/open-badges3-data", { maxRedirects: 0 })
  expect([302, 303, 401, 403, 404]).toContain(response.status())
})

Then("the Open Badges private credential API should deny access", async ({ page }) => {
  const response = await page.request.get("/open-badges/credentials", { maxRedirects: 0 })
  expect([302, 303, 401, 403, 404]).toContain(response.status())
})
