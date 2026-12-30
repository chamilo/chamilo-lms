import { expect, test } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then } = createBdd()

When("I open the mandatory password form with a disposable temporary account", async ({ page }) => {
  const username = process.env.PLAYWRIGHT_TEMP_PASSWORD_USER
  const password = process.env.PLAYWRIGHT_TEMP_PASSWORD_VALUE
  test.skip(!username || !password, "Use a disposable account with a pending temporary password.")

  await page.goto("/login")
  await page.locator("#login:visible").fill(username!)
  await page.locator("#password:visible").fill(password!)
  await page.locator("form.login-section__form button[type='submit']:visible").click()
  await expect(page).toHaveURL(/\/account\/change-password(?:[?#]|$)/)
  await expect(page.getByTestId("temporary-password-layout")).toBeVisible()
})

Then("the temporary password form works without weakening the account guard", async ({ page }) => {
  const backgroundRequests: string[] = []
  page.on("request", (request) => {
    if (["fetch", "xhr"].includes(request.resourceType())) backgroundRequests.push(new URL(request.url()).pathname)
  })
  await page.reload({ waitUntil: "load" })
  await expect(page.getByTestId("temporary-password-layout")).toBeVisible()
  await expect(page.locator("#app")).toHaveCount(0)
  const password = page.locator("#change_password_newPassword")
  await expect(password).toHaveAttribute("type", "password")
  const toggle = page.locator('.toggle-password[data-target="#change_password_newPassword"]')
  await toggle.click()
  await expect(password).toHaveAttribute("type", "text")
  await toggle.click()
  await expect(password).toHaveAttribute("type", "password")
  if (await page.locator("[data-password-castle]").count()) {
    await expect(page.locator("[data-password-castle]")).toHaveAttribute("data-castle-mounted", "true")
  }
  expect(backgroundRequests).toEqual([])
  const blocked = await page.request.get("/check-session", { headers: { Accept: "application/json" } })
  expect(blocked.status()).toBe(403)
  expect(await blocked.json()).toEqual({ error: "password_change_required" })
})
