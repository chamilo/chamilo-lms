import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Then } = createBdd()

Then("I can review the results move form without relocating results", async ({ page }) => {
  await expect(page).toHaveURL(/\/admin\/session-results-move$/)
  await expect(page.locator("#course_id_manual")).toBeVisible()
  await expect(page.locator("#confirm_move")).toHaveCount(0)
  await expect(page.getByRole("button", { name: "Move", exact: true })).toHaveCount(0)
})
