import { readFileSync } from "node:fs"
import { resolve } from "node:path"
import { expect, type Page } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()
const fixturePath = "/__cstudio-reading-aids-test__/index.html"
const names = ["cstudio-reading-green", "cstudio-reading-red", "cstudio-reading-blue"]
const fixture = readFileSync(resolve("tests/playwright/fixtures/cstudio-reading-aids.html"), "utf8")

async function openPanel(page: Page) {
  await page.locator("#access_panel_inclusive").click()
  await expect(page.locator("#cstudio-reading-spacing")).toBeVisible()
}

Given(/^I open the CStudio reading aids fixture (with|without) highlight support$/, async ({ page }, support: string) => {
  // Serve the actual published runtime locally, without LMS data, SCORM tracking or external services.
  await page.route("**/__cstudio-reading-aids-test__/**", async (route) => {
    const filename = new URL(route.request().url()).pathname.split("/").pop()
    if (filename === "index.html") {
      const body = support === "without"
        ? fixture.replace("<script>var projLang = 'en';</script>", "<script>var projLang = 'en'; window.Highlight = undefined;</script>")
        : fixture
      await route.fulfill({ contentType: "text/html; charset=utf-8", body })
    } else if (filename === "jq.js" || filename === "ui-inclusive.js") {
      const path = filename === "jq.js"
        ? "public/plugin/CStudio/resources/jq.js"
        : "public/plugin/CStudio/resources/interfaces/inclusive/ui-inclusive.js"
      await route.fulfill({ contentType: "application/javascript", body: readFileSync(resolve(path)) })
    } else {
      await route.fulfill({ status: 204 })
    }
  })
  await page.goto(fixturePath)
  await page.evaluate(() => {
    localStorage.removeItem("cstudioReadingLineColors")
    localStorage.removeItem("cstudioReadingWordSpacing")
  })
  await page.reload()
  await openPanel(page)
})

Then("both CStudio reading aids are off", async ({ page }) => {
  await expect(page.locator("#cstudio-reading-lines")).toHaveAttribute("aria-pressed", "false")
  await expect(page.locator("#cstudio-reading-spacing")).toHaveAttribute("aria-pressed", "false")
  await expect(page.locator("html")).not.toHaveAttribute("data-cstudio-reading-spacing", "")
  expect(await page.evaluate((keys) => keys.every((key) => !CSS.highlights?.has(key)), names)).toBe(true)
  await expect(page.locator("#reading-content")).toHaveCSS("word-spacing", "0px")
})

When("I enable CStudio colored lines", async ({ page }) => {
  await page.locator("#reading-content").evaluate((element) => {
    element.setAttribute("data-original-markup", element.innerHTML)
  })
  await page.locator("#cstudio-reading-lines").press("Space")
  await expect(page.locator("#cstudio-reading-lines")).toHaveAttribute("aria-pressed", "true")
})

async function expectVisualLines(page: Page) {
  await expect.poll(() => page.evaluate((keys) => {
    const block = document.querySelector("#reading-content")!
    const colorsByY = new Map<number, Set<number>>()
    keys.forEach((key, index) => {
      CSS.highlights.get(key)?.forEach((range) => {
        if (!(range instanceof Range) || !block.contains(range.startContainer)) return
        for (const rect of Array.from(range.getClientRects())) {
          if (rect.width <= 0) continue
          const y = Math.round(rect.top)
          const colors = colorsByY.get(y) ?? new Set<number>()
          colors.add(index)
          colorsByY.set(y, colors)
        }
      })
    })
    const rows = Array.from(colorsByY.entries()).sort((a, b) => a[0] - b[0])
    return rows.length >= 3 && rows.every(([, colors], index) => colors.size === 1 && colors.has(index % keys.length))
  }, names)).toBe(true)
}

Then("CStudio text is highlighted by visual line without changing the content", async ({ page }) => {
  await expectVisualLines(page)
  expect(await page.locator("#reading-content").evaluate((element) => element.innerHTML === element.getAttribute("data-original-markup"))).toBe(true)
  expect(await page.evaluate((keys) => keys.every((key) => {
    const ranges = CSS.highlights.get(key)
    return ranges && Array.from(ranges).every((range) => !range.startContainer.parentElement?.closest("button, .navbar-nav"))
  }), names)).toBe(true)
  expect(await page.evaluate((keys) => {
    const block = document.querySelector("#reading-content")!
    const expected = Array.from(block.querySelectorAll("p"))
      .map((paragraph) => paragraph.textContent ?? "")
      .join("")
      .replace(/\s+/gu, "").length
    let actual = 0
    keys.forEach((key) => {
      CSS.highlights.get(key)?.forEach((range) => {
        if (range instanceof Range && block.contains(range.startContainer)) {
          actual += range.toString().replace(/\s+/gu, "").length
        }
      })
    })
    return actual === expected
  }, names)).toBe(true)
})

When("I enable CStudio word spacing", async ({ page }) => {
  await page.locator("#cstudio-reading-spacing").click()
  await expect(page.locator("#cstudio-reading-spacing")).toHaveAttribute("aria-pressed", "true")
})

Then("CStudio word spacing is increased", async ({ page }) => {
  await expect.poll(() => page.locator("#reading-content").evaluate((element) => parseFloat(getComputedStyle(element).wordSpacing))).toBeGreaterThan(0)
  await expect(page.locator("#navigation")).toHaveCSS("word-spacing", "0px")
})

When("I resize the CStudio reading text and add another block", async ({ page }) => {
  await page.locator("#reading-content").evaluate((element) => {
    if (!(element instanceof HTMLElement)) throw new Error("Missing reading block")
    element.style.width = "190px"
    const block = document.createElement("div")
    block.id = "new-reading-content"
    block.className = "teachdoctextContent"
    block.textContent = "New content must also be highlighted when the learner changes pages."
    element.after(block)
  })
})

Then("CStudio reading highlights follow the new layout and content", async ({ page }) => {
  await expectVisualLines(page)
  await expect.poll(() => page.evaluate((keys) => {
    const block = document.querySelector("#new-reading-content")!
    return keys.some((key) => Array.from(CSS.highlights.get(key) ?? []).some((range) => block.contains(range.startContainer)))
  }, names)).toBe(true)
})

When("I reopen the CStudio reading aids fixture", async ({ page }) => {
  await page.reload()
  await openPanel(page)
})

Then("both CStudio reading aids are restored", async ({ page }) => {
  await expect(page.locator("#cstudio-reading-lines")).toHaveAttribute("aria-pressed", "true")
  await expect(page.locator("#cstudio-reading-spacing")).toHaveAttribute("aria-pressed", "true")
  await expectVisualLines(page)
})

When("I disable both CStudio reading aids", async ({ page }) => {
  await page.locator("#cstudio-reading-lines").click()
  await page.locator("#cstudio-reading-spacing").click()
})

Then("CStudio colored lines are unavailable", async ({ page }) => {
  await expect(page.locator("#cstudio-reading-lines")).toBeDisabled()
  await expect(page.locator("#cstudio-reading-lines")).toHaveAttribute("title", "Colored lines are not supported by this browser.")
})
