import assert from "node:assert/strict"
import { test } from "node:test"
import { buildGeoGebraEmbed, preserveGeoGebraIframeSandbox } from "../../assets/vue/utils/geogebraEmbed.js"

const expectedSource = "https://www.geogebra.org/material/iframe/id/sNhPFDEd/width/800/height/500/border/888888/sdz/true"

test("A public material link produces a canonical sandboxed embed and attribution link", () => {
  for (const value of [
    "https://www.geogebra.org/m/sNhPFDEd",
    " https://geogebra.org/m/sNhPFDEd/?lang=en#part ",
    "https://WWW.GEOGEBRA.ORG/m/sNhPFDEd?x=untrusted",
  ]) {
    const html = buildGeoGebraEmbed(value)
    assert.ok(html.includes(`src="${expectedSource}"`))
    assert.ok(html.includes('sandbox="allow-scripts allow-same-origin"'))
    assert.ok(html.includes('referrerpolicy="no-referrer"'))
    assert.ok(html.includes('href="https://www.geogebra.org/m/sNhPFDEd"'))
    assert.ok(html.includes('rel="noopener noreferrer"'))
    assert.ok(!html.includes("?lang="))
    assert.ok(!html.includes("?x="))
  }
})

test("Only public HTTPS material URLs are accepted", () => {
  for (const value of [
    null, "", "sNhPFDEd", "http://www.geogebra.org/m/sNhPFDEd",
    "//www.geogebra.org/m/sNhPFDEd", "https://www.geogebra.org.evil.test/m/sNhPFDEd",
    "https://www.geogebra.org@evil.test/m/sNhPFDEd", "https://evil.test@www.geogebra.org/m/sNhPFDEd",
    "https://www.geogebra.org:8443/m/sNhPFDEd", "https://www.geogebra.org/m/a/../sNhPFDEd",
    "https://www.geogebra.org/m/a%2Fb", "https://www.geogebra.org/m/a%22onload",
    "https://www.geogebra.org/m/" + "x".repeat(65), "javascript:alert(1)",
    '<iframe src="https://www.geogebra.org/m/sNhPFDEd"></iframe>',
    'https://www.geogebra.org/m/sNhPFDEd" onload="alert(1)',
  ]) assert.equal(buildGeoGebraEmbed(value), null, String(value))
})

test("Query and fragment content are never copied into HTML", () => {
  const html = buildGeoGebraEmbed('https://www.geogebra.org/m/sNhPFDEd?x=%22%3E%3Cscript%3E#x')
  assert.ok(html.includes(expectedSource))
  assert.ok(!html.includes("%22"))
  assert.ok(!html.includes("script%"))
})

test("The existing iframe schema is preserved and sandbox is added once", () => {
  assert.equal(preserveGeoGebraIframeSandbox("img[src|alt],iframe[src|title|allowfullscreen]"),
    "img[src|alt],iframe[src|title|allowfullscreen|sandbox]")
  assert.equal(preserveGeoGebraIframeSandbox("iframe[src|sandbox]"), "iframe[src|sandbox]")
  assert.ok(preserveGeoGebraIframeSandbox("img[src|alt]").startsWith("img[src|alt],iframe["))
  assert.ok(preserveGeoGebraIframeSandbox("").includes("sandbox"))
})
