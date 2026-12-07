import assert from "node:assert/strict"
import { readFileSync } from "node:fs"
import { test } from "node:test"
import { runInNewContext } from "node:vm"

const commands = (value) => String(value ?? "").split(/[|\s]+/).filter(Boolean)
for (const theme of ["chamilo", "chamilo3"]) {
  const source = readFileSync(new URL(`../../var/themes/${theme}/tiny-settings.js`, import.meta.url), "utf8")
  const load = () => {
    const window = { tinymce: { init: (config) => config } }
    runInNewContext(source, { window })
    return window
  }
  test(`${theme}: mapping survives both editor config merges when enabled`, () => {
    const window = load()
    const final = window.tinymce.init(window.buildTinyMceConfig({
      chamiloVueEditor: true,
      plugins: "mapping mathjax translatehtml",
      extended_valid_elements: "img[src|alt|class|width]",
    }))
    assert.equal(commands(final.toolbar).filter((item) => item === "mapping").length, 1)
    assert.equal(commands(final.plugins).filter((item) => item === "mapping").length, 1)
    assert.match(final.external_plugins.mapping, /\/tinymce_plugins\/mapping\/plugin\.js\?v=/)
    assert.match(final.extended_valid_elements, /img\[src\|alt\|class\|width\|usemap\]/)
    assert.match(final.extended_valid_elements, /map\[[^\]]*data-chamilo-map-width\|data-chamilo-map-height\]/)
    for (const button of ["image", "mathjax", "translatehtml"]) assert.ok(commands(final.toolbar).includes(button))
    assert.ok(!commands(final.toolbar).includes("save"))
  })
  test(`${theme}: OFF hides authoring but retains existing map markup`, () => {
    const window = load()
    const final = window.tinymce.init(window.buildTinyMceConfig({
      chamiloVueEditor: true,
      extended_valid_elements: "img[src|alt|height]",
    }))
    assert.ok(!commands(final.plugins).includes("mapping"))
    assert.ok(!commands(final.toolbar).includes("mapping"))
    assert.equal(final.external_plugins.mapping, undefined)
    assert.match(final.extended_valid_elements, /img\[src\|alt\|height\|usemap\]/)
    assert.match(final.extended_valid_elements, /map\[[^\]]*data-chamilo-map-width/)
  })
  test(`${theme}: legacy editor keeps native image schema and loads mapping`, () => {
    const window = load()
    const final = window.tinymce.init(window.buildTinyMceConfig({ plugins: "mapping" }))
    assert.ok(commands(final.toolbar).includes("mapping"))
    assert.ok(!final.extended_valid_elements.split(",").some((item) => item.startsWith("img[")))
  })
}

// TinyMCE 5 calls the registered plugin with new, not as an ordinary callback.
test("mapping registers a constructible TinyMCE 5 plugin", () => {
  const source = readFileSync(
    new URL("../../public/libs/editor/tinymce_plugins/mapping/plugin.js", import.meta.url),
    "utf8",
  )
  let Plugin
  let button
  runInNewContext(source, {
    tinymce: { PluginManager: { add: (name, factory) => {
      assert.equal(name, "mapping")
      Plugin = factory
    } } },
  })
  const editor = {
    getParam: () => "en",
    translate: (value) => value,
    ui: { registry: { addButton: (name, definition) => {
      assert.equal(name, "mapping")
      button = definition
    } } },
  }
  new Plugin(editor, "/libs/editor/tinymce_plugins/mapping", editor.$)
  assert.equal(button.text, "Image map")
  assert.equal(typeof button.onAction, "function")
})
