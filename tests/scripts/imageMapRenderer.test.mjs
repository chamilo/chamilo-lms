import assert from "node:assert/strict"
import { readFileSync } from "node:fs"
import { test } from "node:test"
import { runInNewContext } from "node:vm"

const source = readFileSync(new URL("../../public/libs/editor/tinymce_plugins/mapping/render.js", import.meta.url), "utf8")
function node(attributes, properties = {}) {
  return {
    getAttribute: (name) => attributes[name] ?? null,
    setAttribute: (name, value) => { attributes[name] = value },
    ...properties,
  }
}
function fixture(metadata, imageProps = {}, shared = false) {
  const rect = node({ shape: "rect", coords: "20,20,100,80" })
  const circle = node({ shape: "circle", coords: "100,50,20" })
  const poly = node({ shape: "poly", coords: "20,20,100,20,80,80" })
  const map = node({ name: "map1", ...metadata }, { querySelectorAll: () => [rect, circle, poly] })
  const image = node({ usemap: "#map1" }, {
    naturalWidth: 400, naturalHeight: 200, width: 100, height: 50, style: {}, addEventListener() {}, ...imageProps,
  })
  let resize
  class ResizeObserver {
    constructor(callback) { resize = callback }
    observe() {}
  }
  runInNewContext(source, {
    document: { readyState: "complete", querySelectorAll: (selector) => selector.startsWith("img") ? (shared ? [image, image] : [image]) : [map] },
    window: {}, ResizeObserver,
  })
  return { rect, circle, poly, image, resize }
}
test("new maps scale from authored size, not from the image's natural size or previous resize", () => {
  const f = fixture({ "data-chamilo-map-width": "200", "data-chamilo-map-height": "100" })
  assert.equal(f.rect.getAttribute("coords"), "10,10,50,40")
  assert.equal(f.circle.getAttribute("coords"), "50,25,10")
  assert.equal(f.poly.getAttribute("coords"), "10,10,50,10,40,40")
  f.image.width = 200
  f.image.height = 100
  f.resize()
  assert.equal(f.rect.getAttribute("coords"), "20,20,100,80")
  f.image.width = 100
  f.image.height = 50
  f.resize()
  assert.equal(f.rect.getAttribute("coords"), "10,10,50,40")
})
test("legacy map coordinates use the authored fixed image dimensions when present", () => {
  const f = fixture({}, { style: { width: "200px", height: "100px" } })
  assert.equal(f.rect.getAttribute("coords"), "10,10,50,40")
})
test("maps shared by images are not destructively rescaled", () => {
  const f = fixture({}, {}, true)
  assert.equal(f.rect.getAttribute("coords"), "20,20,100,80")
  assert.equal(f.resize, undefined)
})
