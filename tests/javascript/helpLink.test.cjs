const assert = require("node:assert/strict")
const { copyFileSync, mkdirSync } = require("node:fs")
const { join } = require("node:path")
const { pathToFileURL } = require("node:url")
const { describe, it, before } = require("node:test")

const helperSrc = join(__dirname, "../../assets/vue/utils/helpLink.js")
const helperCopy = join("/tmp/jsdomtest", "helpLink.mjs")

let resolveHelpUrl
let DOCS_BASE_URL

before(async () => {
  mkdirSync("/tmp/jsdomtest", { recursive: true })
  copyFileSync(helperSrc, helperCopy)
  const mod = await import(pathToFileURL(helperCopy).href)
  resolveHelpUrl = mod.resolveHelpUrl
  DOCS_BASE_URL = mod.DOCS_BASE_URL
})

describe("resolveHelpUrl", () => {
  it("sends administrators on admin pages to the administration guide", () => {
    const expected = `${DOCS_BASE_URL}/administration-guide/admin-guide`

    assert.equal(resolveHelpUrl("/admin", { isAdmin: true, isTeacher: true }), expected)
    assert.equal(resolveHelpUrl("/main/admin/settings.php", { isAdmin: true, isTeacher: true }), expected)
  })

  it("does not treat paths that only start with admin as admin pages", () => {
    assert.equal(
      resolveHelpUrl("/administrator-stuff", { isAdmin: true, isTeacher: true }),
      `${DOCS_BASE_URL}/teacher-guide/teacher-guide`,
    )
  })

  it("documents the course home page for teachers and students", () => {
    assert.equal(
      resolveHelpUrl("/course/15/home", { isCourseTeacher: true }),
      `${DOCS_BASE_URL}/teacher-guide/teacher-guide/creating-your-course/course-homepage`,
    )
    assert.equal(
      resolveHelpUrl("/course/15/home", { isCourseTeacher: false }),
      `${DOCS_BASE_URL}/student-guide/student-guide/courses/course-tools-overview`,
    )
  })

  it("documents Vue and legacy course tools", () => {
    assert.equal(
      resolveHelpUrl("/resources/document/12/", { isCourseTeacher: true }),
      `${DOCS_BASE_URL}/teacher-guide/teacher-guide/adding-content/documents`,
    )
    assert.equal(
      resolveHelpUrl("/main/lp/lp_controller.php", { isCourseTeacher: false }),
      `${DOCS_BASE_URL}/student-guide/student-guide/courses/following-a-learning-path`,
    )
    assert.equal(
      resolveHelpUrl("/main/exercise/exercise.php", { isCourseTeacher: true }),
      `${DOCS_BASE_URL}/teacher-guide/teacher-guide/assessing-learners/exercises`,
    )
  })

  it("falls back to the course tools overview for students on tools without a student page", () => {
    assert.equal(
      resolveHelpUrl("/resources/glossary/3/", { isCourseTeacher: false }),
      `${DOCS_BASE_URL}/student-guide/student-guide/courses/course-tools-overview`,
    )
  })

  it("falls back to the guide that fits the user elsewhere", () => {
    assert.equal(resolveHelpUrl("/courses", { isTeacher: true }), `${DOCS_BASE_URL}/teacher-guide/teacher-guide`)
    assert.equal(resolveHelpUrl("/courses", {}), `${DOCS_BASE_URL}/student-guide/student-guide`)
    assert.equal(resolveHelpUrl(undefined), `${DOCS_BASE_URL}/student-guide/student-guide`)
  })
})
