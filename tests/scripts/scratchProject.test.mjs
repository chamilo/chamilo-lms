import assert from "node:assert/strict"
import { test } from "node:test"
import { parseScratchProjectUrl, scratchEmbedsEnabled } from "../../assets/vue/utils/scratchProject.js"

const expected = {
  url: "https://scratch.mit.edu/projects/104/",
  embedUrl: "https://scratch.mit.edu/projects/104/embed",
}

test("Public project and embed URLs resolve to the same canonical project", () => {
  for (const value of [
    "https://scratch.mit.edu/projects/104",
    "https://scratch.mit.edu/projects/104/",
    " https://scratch.mit.edu/projects/104/embed/ ",
    "https://SCRATCH.MIT.EDU/projects/104/?from=copy#part",
    "https://scratch.mit.edu/projects/104/embed?autostart=false",
  ]) {
    assert.deepEqual(parseScratchProjectUrl(value), expected)
  }
})

test("The parser never forwards query strings, fragment data or noncanonical paths", () => {
  assert.deepEqual(parseScratchProjectUrl("https://scratch.mit.edu/projects/104?x=%22%3E%3Cscript%3E#abc"), expected)
  for (const value of [
    "https://scratch.mit.edu/projects/104/editor",
    "https://scratch.mit.edu/projects/embed/104/",
    "https://scratch.mit.edu/projects/104/../105",
    "https://scratch.mit.edu/projects/%31%30%34",
    "https://scratch.mit.edu/projects/104/embed/extra",
    "https://scratch.mit.edu/projects/104\\embed",
    "https://scratch.mit.edu/projects/104?x=bad value",
  ]) {
    assert.equal(parseScratchProjectUrl(value), null, value)
  }
})

test("Only the exact HTTPS Scratch origin is accepted", () => {
  for (const value of [
    "http://scratch.mit.edu/projects/104/",
    "//scratch.mit.edu/projects/104/",
    "https://scratch.mit.edu.evil.test/projects/104/",
    "https://www.scratch.mit.edu/projects/104/",
    "https://scratch.mit.edu@evil.test/projects/104/",
    "https://evil.test@scratch.mit.edu/projects/104/",
    "https://scratch.mit.edu:443/projects/104/",
    "https://scratch.mit.edu./projects/104/",
    "https://evil.test/projects/104/",
    "javascript:alert(1)",
    "data:text/html,<iframe></iframe>",
  ]) {
    assert.equal(parseScratchProjectUrl(value), null, value)
  }
})

test("Free text, pasted markup and malformed project identifiers are not interpreted as embeds", () => {
  for (const value of [
    null, undefined, 104, {}, [], "", "104", "My answer is https://scratch.mit.edu/projects/104/",
    "https://scratch.mit.edu/projects/104/\nAnother line",
    '<iframe src="https://scratch.mit.edu/projects/104/embed"></iframe>',
    '<a href="https://scratch.mit.edu/projects/104/">Scratch</a>',
    'https://scratch.mit.edu/projects/104/" onload="alert(1)',
    "https://scratch.mit.edu/projects/0/",
    "https://scratch.mit.edu/projects/-104/",
    "https://scratch.mit.edu/projects/01/",
    "https://scratch.mit.edu/projects/1234567890123456/",
  ]) {
    assert.equal(parseScratchProjectUrl(value), null, String(value))
  }
})

test("Both existing platform switches are required for iframe preview", () => {
  const getSetting = (insertHtml, iframe) => (key) => ({
    "editor.enabled_insertHtml": insertHtml,
    "editor.enable_iframe_inclusion": iframe,
  })[key]

  for (const yes of [true, "true", "1", 1, "yes", "on"]) {
    assert.equal(scratchEmbedsEnabled(getSetting(yes, yes)), true)
  }
  for (const no of [false, "false", "0", 0, "", null, undefined]) {
    assert.equal(scratchEmbedsEnabled(getSetting(no, true)), false)
    assert.equal(scratchEmbedsEnabled(getSetting(true, no)), false)
  }
})
