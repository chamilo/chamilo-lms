import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { When, Then } = createBdd()
const editorId = "item_content"
const sourceFor = (id: string) =>
  `https://www.geogebra.org/material/iframe/id/${id}/width/800/height/500/border/888888/sdz/true`

// The seeds do not enrol the seeded users in TEMP, so subscribe them here. The picker is
// server-rendered and only lists users not yet enrolled, so a missing link means "already
// enrolled" as soon as the page has loaded: no need to poll for it.
When("I enroll {string} in the GeoGebra fixture course with status {int}", async ({ page }, username: string, status: number) => {
  const current = new URL(page.url())
  const cid = current.pathname.match(/^\/course\/(\d+)\/home$/)?.[1] ?? current.searchParams.get("cid")
  if (!cid || !/^\d+$/.test(cid) || ![1, 5].includes(status)) throw new Error("Invalid GeoGebra fixture course context.")
  await page.goto(`/main/user/subscribe_user.php?keyword=${encodeURIComponent(username)}&type=${status}&cid=${cid}`)
  // The rows show names, not usernames: rely on the keyword filter and refuse an ambiguous match.
  const register = page.locator('a[href*="Registerister=yes"]')
  const count = await register.count()
  if (count > 1) throw new Error(`Keyword "${username}" matches several users.`)
  if (1 === count) {
    await register.click()
    // The reloaded picker no longer lists an enrolled user.
    await expect(register).toHaveCount(0)
  }
})

When("I open the GeoGebra document creation form", async ({ page }) => {
  await page.waitForURL((url) => /^\/resources\/document\/\d+\/?$/.test(url.pathname))
  // Keep automated tests independent of the third-party service.
  await page.route("https://www.geogebra.org/**", (route) =>
    route.fulfill({ contentType: "text/html", body: "<p>GeoGebra test material</p>" }),
  )
  // Client-side navigation, as a user would: a full reload boots the whole SPA again.
  await page.getByRole("button", { name: "New document", exact: true }).click()
  await page.waitForURL((url) => /^\/resources\/document\/\d+\/create$/.test(url.pathname))
  await expect(page.locator("#title")).toBeVisible()
  await page.waitForFunction((id) => Boolean((window as any).tinymce?.get(id)?.initialized), editorId)
})

async function openMaterialDialog(page: Page, url: string) {
  const button = page.locator(".tox-tinymce").getByRole("button", { name: /^(Insert )?GeoGebra$/ })
  await expect(button).toBeVisible()
  await expect(page.locator(`#${editorId}-geogebra`)).toHaveCount(0)
  await button.click()
  const dialog = page.getByRole("dialog").filter({ hasText: "GeoGebra material URL" })
  await expect(dialog).toBeVisible()
  await dialog.getByRole("textbox").fill(url)
  await dialog.getByRole("button", { name: "Insert GeoGebra", exact: true }).click()
  return dialog
}

When("I attempt to insert an invalid GeoGebra URL", async ({ page }) => {
  const dialog = await openMaterialDialog(page, "https://www.geogebra.org.example.com/m/sNhPFDEd")
  await expect(page.getByText("Enter a valid GeoGebra material URL.", { exact: true })).toBeVisible()
  await page.getByRole("button", { name: "OK", exact: true }).click()
  await dialog.getByRole("button", { name: "Cancel", exact: true }).click()
})

When("I insert the GeoGebra material {string}", async ({ page }, url: string) => {
  const dialog = await openMaterialDialog(page, url)
  await expect(dialog).toHaveCount(0)
})

async function editorHtml(page: Page) {
  return page.evaluate((id) => (window as any).tinymce?.get(id)?.getContent() || "", editorId)
}

Then("the GeoGebra editor should have no material iframe", async ({ page }) => {
  expect(await editorHtml(page)).not.toContain("/material/iframe/id/")
})

async function expectMaterial(page: Page, html: string, id: string) {
  const attributes = await page.evaluate(({ html, source }) => {
    const document = new DOMParser().parseFromString(html, "text/html")
    const frame = Array.from(document.querySelectorAll("iframe")).find((node) => node.getAttribute("src") === source)
    return frame
      ? {
          sandbox: frame.getAttribute("sandbox"),
          referrerPolicy: frame.getAttribute("referrerpolicy"),
          hasSrcdoc: frame.hasAttribute("srcdoc"),
        }
      : null
  }, { html, source: sourceFor(id) })
  expect(attributes).toEqual({
    sandbox: "allow-scripts allow-same-origin",
    referrerPolicy: "no-referrer",
    hasSrcdoc: false,
  })
  expect(html).toContain(`https://www.geogebra.org/m/${id}`)
}

Then("the GeoGebra editor should contain material {string}", async ({ page }, id: string) => {
  // Also covers the edit page, whose document fetch can outlast the default timeout.
  await expect.poll(() => editorHtml(page), { timeout: 60_000 }).toContain(sourceFor(id))
  await expectMaterial(page, await editorHtml(page), id)
  const editorFrame = page.frameLocator(`#${editorId}_ifr`)
  const placeholder = editorFrame.locator(`img[data-mce-object="iframe"][data-mce-p-src="${sourceFor(id)}"]`)
  await expect(placeholder).toBeVisible()
  await expect(editorFrame.locator(`iframe[src="${sourceFor(id)}"]`)).toHaveCount(0)
})

Then("the saved GeoGebra document {string} should contain material {string}", async ({ page }, title: string, id: string) => {
  await page.waitForURL((url) => /^\/resources\/document\/\d+\/?$/.test(url.pathname))
  const link = page.locator(".p-datatable tbody tr").filter({ hasText: title }).getByRole("link", { name: title })
  // The list reloads after the save redirect; on a cold server that takes longer than the default.
  await expect(link).toBeVisible({ timeout: 60_000 })
  const href = await link.getAttribute("href")
  if (!href) throw new Error("Missing saved document URL.")
  const url = new URL(href, page.url())
  if (url.origin !== new URL(page.url()).origin) throw new Error("Unexpected external document URL.")
  const response = await page.request.get(url.toString())
  expect(response.ok()).toBe(true)
  await expectMaterial(page, await response.text(), id)

  // Check actual browser rendering rather than accepting a fallback link or an
  // iframe URL merely present in HTML. The external app is deterministic in CI.
  const viewer = await page.context().newPage()
  try {
    await viewer.route(sourceFor(id), (route) => route.fulfill({
      contentType: "text/html",
      body: `<button onclick="this.textContent='Interacted'">Interact</button>`,
    }))
    await viewer.goto(url.toString())
    const selector = `iframe[src="${sourceFor(id)}"]`
    const frame = viewer.locator(selector)
    await expect(frame).toBeVisible()
    await expect(frame).toHaveAttribute("sandbox", "allow-scripts allow-same-origin")
    await frame.scrollIntoViewIfNeeded()
    const button = viewer.frameLocator(selector).getByRole("button", { name: "Interact" })
    await expect(button).toBeVisible()
    await button.click()
    await expect(viewer.frameLocator(selector).getByRole("button", { name: "Interacted" })).toBeVisible()
  } finally {
    await viewer.close()
  }
})

Then("the learner should not have edit access to the GeoGebra document {string}", async ({ page }, title: string) => {
  const row = page.locator(".p-datatable tbody tr").filter({ hasText: title })
  await expect(row).toBeVisible()
  await expect(row.getByTitle("Edit")).toHaveCount(0)
})

When("I delete the GeoGebra document {string}", async ({ page }, title: string) => {
  const row = page.locator(".p-datatable tbody tr").filter({ hasText: title })
  await expect(row).toBeVisible({ timeout: 60_000 })
  await row.getByTitle("Delete").click()
  // The button's accessible name starts with its icon glyph, so "Yes" cannot be matched exactly.
  await page.getByRole("dialog").filter({ hasText: title }).getByRole("button", { name: /\bYes$/ }).click()
  await expect(row).toHaveCount(0)
})

Then("the GeoGebra toolbar should be unavailable and iframes blocked", async ({ page }) => {
  await expect(page.locator(".tox-tinymce").getByRole("button", { name: /^(Insert )?GeoGebra$/ })).toHaveCount(0)
  await expect(page.locator(`#${editorId}-geogebra`)).toHaveCount(0)
  const invalidElements = await page.evaluate((id) => String((window as any).tinymce?.get(id)?.settings?.invalid_elements || ""), editorId)
  expect(invalidElements.split(",").map((value) => value.trim())).toContain("iframe")
})
