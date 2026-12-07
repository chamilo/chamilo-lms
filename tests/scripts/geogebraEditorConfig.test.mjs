import assert from "node:assert/strict"
import { readFileSync } from "node:fs"
import { test } from "node:test"
import { runInNewContext } from "node:vm"
import { preserveGeoGebraIframeSandbox } from "../../assets/vue/utils/geogebraEmbed.js"

const commands = (value) => String(value ?? "").split(/[|\s]+/).filter(Boolean)
const elements = (value) => String(value ?? "").split(",").map((entry) => entry.trim())

for (const theme of ["chamilo", "chamilo3"]) {
  const source = readFileSync(new URL(`../../var/themes/${theme}/tiny-settings.js`, import.meta.url), "utf8")
  const load = () => {
    const window = { tinymce: { init: (config) => config } }
    runInNewContext(source, { window })
    return window
  }

  test(`${theme}: both settings enabled survive the actual wrapped init and keep the toolbar button`, () => {
    const window = load()
    const input = {
      chamiloVueEditor: true,
      chamiloGeogebra: true,
      chamiloDocumentSave: true,
      chamiloEditorFeatures: { enabledInsertHtml: true, enableIframeInclusion: true },
      extended_valid_elements: preserveGeoGebraIframeSandbox("iframe[src|allowfullscreen],img[src|alt]"),
      plugins: "mathjax translatehtml",
    }
    const first = window.buildTinyMceConfig(input)
    const final = window.tinymce.init(first)
    assert.equal(final.chamiloEditorFeatures.enabledInsertHtml, true)
    assert.equal(final.chamiloEditorFeatures.enableIframeInclusion, true)
    assert.ok(!elements(final.invalid_elements).includes("iframe"))
    assert.ok(elements(final.valid_children).includes("+p[iframe]"))
    assert.ok(elements(final.valid_children).includes("+div[iframe]"))
    const rules = elements(final.extended_valid_elements).filter((entry) => entry.startsWith("iframe["))
    assert.equal(rules.length, 1)
    for (const attr of ["src", "sandbox", "allowfullscreen", "referrerpolicy"]) {
      assert.ok(rules[0].slice(7, -1).split("|").includes(attr), attr)
    }
    for (const name of ["chamiloGeogebra", "chamiloSave", "mathjax", "translatehtml", "image", "media"]) {
      assert.equal(commands(final.toolbar).filter((item) => item === name).length, 1, name)
    }
    assert.ok(!commands(final.toolbar).includes("save"))
    assert.equal(final.media_live_embeds, false)
  })

  test(`${theme}: either disabled switch continues to block iframes and the button`, () => {
    const window = load()
    for (const [enabledInsertHtml, enableIframeInclusion] of [[false, true], [true, false], [false, false]]) {
      const final = window.tinymce.init(window.buildTinyMceConfig({
        chamiloVueEditor: true,
        chamiloGeogebra: true,
        chamiloEditorFeatures: { enabledInsertHtml, enableIframeInclusion },
      }))
      assert.ok(elements(final.invalid_elements).includes("iframe"))
      assert.ok(!commands(final.toolbar).includes("chamiloGeogebra"))
    }
  })

  test(`${theme}: non-opted-in editors retain iframe policy without exposing GeoGebra`, () => {
    const window = load()
    for (const chamiloVueEditor of [true, false]) {
      const final = window.tinymce.init(window.buildTinyMceConfig({
        chamiloVueEditor,
        chamiloEditorFeatures: { enabledInsertHtml: "true", enableIframeInclusion: "true" },
      }))
      assert.ok(!elements(final.invalid_elements).includes("iframe"))
      assert.ok(!commands(final.toolbar).includes("chamiloGeogebra"))
    }
    const defaultConfig = window.tinymce.init(window.buildTinyMceConfig({}))
    assert.ok(elements(defaultConfig.invalid_elements).includes("iframe"))
    assert.ok(!commands(defaultConfig.toolbar).includes("chamiloGeogebra"))
  })

  test(`${theme}: learner media restriction and copy/paste policy survive the second merge`, () => {
    const window = load()
    const final = window.tinymce.init(window.buildTinyMceConfig({
      chamiloVueEditor: true,
      chamiloEditorFeatures: { isLearner: true, youtubeForStudents: false, blockCopyPasteForStudents: true },
    }))
    assert.ok(!commands(final.plugins).includes("media"))
    assert.ok(!commands(final.toolbar).includes("media"))
    assert.equal(final.paste_block_drop, true)
    assert.ok(elements(final.invalid_elements).includes("iframe"))
  })
}
