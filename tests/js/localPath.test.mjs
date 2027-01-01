import assert from "node:assert/strict"
import test from "node:test"
import { toLocalPath } from "../../assets/vue/utils/localPath.js"

const site = "https://lms.example"
globalThis.window = { location: { origin: site } }

test("a path of this site keeps its query and hash", () => {
  assert.equal(toLocalPath("/main/work/work.php?cid=1&sid=2#top"), "/main/work/work.php?cid=1&sid=2#top")
  assert.equal(toLocalPath("/"), "/")
})

// The result goes to window.location or to a link: whatever the browser reads in it must stay on this site.
test("no value leads to another site", () => {
  const values = [
    "//other.example/a",
    "/\\other.example/a",
    "/\t/other.example/a",
    "/\n/other.example/a",
    "/x/..//other.example/a",
    "/.//other.example/a",
    "/x/..\\\\other.example/a",
    "///other.example/a",
  ]

  for (const value of values) {
    const path = toLocalPath(value)
    assert.equal(new URL(path, `${site}/login`).origin, site, JSON.stringify(value))
    assert.doesNotMatch(path, /^\/[/\\]/, JSON.stringify(value))
  }
})

test("anything that is not a path is refused", () => {
  for (const value of [
    "",
    "https://other.example/a",
    `${site}/a`,
    "javascript:alert(1)",
    "a/b",
    null,
    undefined,
    ["/a"],
  ]) {
    assert.equal(toLocalPath(value), "")
  }
})
