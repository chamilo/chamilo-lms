import { readFileSync } from "node:fs"
import { resolve } from "node:path"
import { expect } from "@playwright/test"
import { createBdd } from "playwright-bdd"

const { Given, When, Then } = createBdd()

// Exercise the actual sizing helper in a browser, with no course data or external network requests.
const fixture = `<!doctype html>
<div style="width:960px">
  <figure style="width:800px;margin:0">
    <iframe id="youtube" src="https://www.youtube.com/embed/test" width="640" height="360" allowfullscreen></iframe>
  </figure>
</div>
<iframe id="vimeo" src="https://player.vimeo.com/video/123" style="width:600px;height:450px"></iframe>
<video id="native-video" width="720" height="405" controls></video>
<iframe id="narrow" src="https://www.youtube-nocookie.com/embed/test" width="640" height="360" style="max-width:240px"></iframe>
<iframe id="geogebra" src="https://www.geogebra.org/material/iframe/id/test" width="200" height="100" sandbox="allow-scripts allow-same-origin"></iframe>
<iframe id="unrelated" src="https://example.org/youtube.com/embed/test" width="200" height="100"></iframe>
<div style="position:relative;height:100px">
  <iframe id="positioned" src="https://www.youtube.com/embed/test" style="position:absolute;width:100%;height:100%"></iframe>
</div>
<iframe id="full-height" src="https://www.youtube.com/embed/test" style="width:100%;height:100%"></iframe>`

Given("an isolated HTML document with fixed-width and responsive video embeds", async ({ page }) => {
  await page.route("**/*", (route) => route.abort())
  await page.setViewportSize({ width: 390, height: 844 })
  const escaped = fixture.replaceAll("&", "&amp;").replaceAll('"', "&quot;").replaceAll("<", "&lt;")
  await page.setContent(`<!doctype html>
    <style>body{margin:0}iframe{display:block;width:100%;height:800px;border:0}</style>
    <iframe id="course-document" srcdoc="${escaped}"></iframe>
    <iframe id="foreign" src="data:text/html,%3Cp%3Eforeign%3C/p%3E"></iframe>
    <iframe id="isolated" sandbox="allow-same-origin" srcdoc="${escaped}"></iframe>`)
})

When("responsive course video sizing is applied", async ({ page }) => {
  const source = readFileSync(resolve("assets/vue/utils/responsiveEmbeddedVideos.js"), "utf8")
  // Evaluate the real module in the fixture page, without a webpack or LMS server dependency.
  const counts = await page.evaluate(`(function () {
    ${source.replace("export function", "function")}
    const frame = document.querySelector('#course-document');
    return [makeEmbeddedVideosResponsive(frame), makeEmbeddedVideosResponsive(frame),
      makeEmbeddedVideosResponsive(document.querySelector('#foreign')),
      makeEmbeddedVideosResponsive(document.querySelector('#isolated'))];
  })()`)
  expect(counts).toEqual([4, 0, 0, 0])
})

Then("the videos should fit the document at mobile and desktop widths", async ({ page }) => {
  const documentFrame = page.frameLocator("#course-document")
  for (const width of [320, 390, 768, 1280]) {
    await page.setViewportSize({ width, height: 844 })
    const sizes = await documentFrame.locator("body").evaluate((body) => {
      const root = body.ownerDocument.documentElement
      const media = ["youtube", "vimeo", "native-video", "narrow"].map((id) => {
        const rect = body.querySelector(`#${id}`)!.getBoundingClientRect()
        return { width: rect.width, height: rect.height }
      })
      return { viewport: root.clientWidth, scroll: root.scrollWidth, media }
    })
    expect(sizes.scroll).toBeLessThanOrEqual(sizes.viewport)
    for (const [index, ratio] of [640 / 360, 600 / 450, 720 / 405, 640 / 360].entries()) {
      expect(sizes.media[index].width / sizes.media[index].height).toBeCloseTo(ratio, 1)
    }
    expect(sizes.media[3].width).toBeLessThanOrEqual(240)
    if (width === 1280) {
      expect(sizes.media.map((media) => media.width)).toEqual([640, 600, 720, 240])
    }
  }
})

Then("unrelated, positioned and isolated frames should remain unchanged", async ({ page }) => {
  const documentFrame = page.frameLocator("#course-document")
  expect(await documentFrame.locator("#geogebra").getAttribute("style")).toBeNull()
  await expect(documentFrame.locator("#geogebra")).toHaveAttribute("sandbox", "allow-scripts allow-same-origin")
  expect(await documentFrame.locator("#unrelated").getAttribute("style")).toBeNull()
  await expect(documentFrame.locator("#positioned")).toHaveAttribute(
    "style",
    "position:absolute;width:100%;height:100%",
  )
  await expect(documentFrame.locator("#full-height")).toHaveAttribute("style", "width:100%;height:100%")
  await expect(documentFrame.locator("#youtube")).toHaveAttribute("src", "https://www.youtube.com/embed/test")
  await expect(documentFrame.locator("#youtube")).toHaveAttribute("width", "640")
  expect(await page.frameLocator("#isolated").locator("#youtube").getAttribute("style")).toBeNull()
})
