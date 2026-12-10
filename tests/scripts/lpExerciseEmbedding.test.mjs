import assert from "node:assert/strict"
import { readFileSync } from "node:fs"
import test from "node:test"
import vm from "node:vm"

const source = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), "utf8")
const helpers = await import(`data:text/javascript;base64,${Buffer.from(source("assets/vue/utils/lpExerciseEmbedding.js")).toString("base64")}`)
const {
  LP_EXERCISE_CONTEXT_PROVIDER,
  courseContextKey,
  getLpExerciseContext,
  getLpExerciseFrameContext,
  sameUserRoles,
  readLpExerciseParentContext,
  isInitialLpExerciseOverviewLoad,
} = helpers

const origin = "https://chamilo.test"
const contextUrl = `${origin}/resources/exercise/12/34/overview?cid=13&sid=0&gid=0&origin=learnpath&embedded=1&lp_init=1&lp_id=56&item_id=78&learnpath_id=56&learnpath_item_id=78&learnpath_item_view_id=90`
const parentUrl = `${origin}/resources/lp/12/56/runtime?cid=13&sid=0&gid=0&item_id=78`
const user = { id: 10, roles: ["ROLE_USER", "ROLE_CURRENT_COURSE_STUDENT"] }

function makeWindow({ parent = parentUrl, url = contextUrl, className = true } = {}) {
  return {
    location: new URL(url),
    parent: { location: new URL(parent) },
    frameElement: { classList: { contains: (name) => className && name === "lp-runtime-iframe" } },
  }
}

test("accepts only native LP exercise paths and consistent identifiers", () => {
  assert.deepEqual(getLpExerciseContext(contextUrl, origin), {
    cid: 13, sid: 0, gid: 0, lpId: 56, itemId: 78, itemViewId: 90, page: "overview", href: contextUrl,
  })
  assert.equal(getLpExerciseContext(contextUrl.replace("/overview?", "/player?"), origin).page, "player")
  assert.equal(getLpExerciseContext(contextUrl.replace("/overview?", "/result/23?"), origin).page, "result/23")
  assert.equal(getLpExerciseContext(contextUrl.replace("view_id=90", "view_id=0"), origin).itemViewId, 0)
})

test("rejects foreign origins, legacy pages, ambiguous and inconsistent context", () => {
  for (const url of [
    contextUrl.replace(origin, "https://external.test"),
    contextUrl.replace("/resources/exercise/12/34/overview", "/main/exercise/exercise.php"),
    contextUrl.replace("origin=learnpath", "origin=course"),
    contextUrl.replace("embedded=1", "embedded=0"),
    contextUrl.replace("lp_init=1", "lp_init=0"),
    contextUrl.replace("learnpath_id=56", "learnpath_id=57"),
    contextUrl.replace("learnpath_item_id=78", "learnpath_item_id=77"),
    contextUrl.replace("cid=13", "cid=0"),
    contextUrl.replace("sid=0", "sid=-1"),
    `${contextUrl}&cid=14`, `${contextUrl}&embedded=1`,
  ]) {
    assert.equal(getLpExerciseContext(url, origin), null, url)
  }
})

test("requires the real same-origin LP iframe, not a direct URL or another course", () => {
  assert.ok(getLpExerciseFrameContext(contextUrl, makeWindow()))
  const direct = makeWindow()
  direct.parent = direct
  assert.equal(getLpExerciseFrameContext(contextUrl, direct), null)
  for (const parent of [
    parentUrl.replace("/12/56/", "/12/57/"),
    parentUrl.replace("cid=13", "cid=14"),
    parentUrl.replace("sid=0", "sid=1"),
    parentUrl.replace("gid=0", "gid=3"),
    parentUrl.replace("item_id=78", "item_id=79"),
    parentUrl.replace(origin, "https://external.test"),
  ]) {
    assert.equal(getLpExerciseFrameContext(contextUrl, makeWindow({ parent })), null)
  }
  assert.equal(getLpExerciseFrameContext(contextUrl, makeWindow({ className: false })), null)
  const blocked = makeWindow()
  Object.defineProperty(blocked.parent, "location", { get() { throw new Error("Cross-origin") } })
  assert.equal(getLpExerciseFrameContext(contextUrl, blocked), null)
})

test("recognizes an initial LP URL without an explicit current item", () => {
  assert.ok(getLpExerciseFrameContext(contextUrl, makeWindow({ parent: parentUrl.replace("&item_id=78", "") })))
})

test("does not consider different identities or role sets equivalent", () => {
  assert.ok(sameUserRoles(user, { id: "10", roles: [...user.roles].reverse() }))
  assert.equal(sameUserRoles(user, { ...user, id: 11 }), false)
  assert.equal(sameUserRoles(user, { ...user, roles: ["ROLE_USER"] }), false)
  assert.equal(sameUserRoles(null, user), false)
})

test("parent snapshot is cloned and missing, failed, or provisional contexts fall back", () => {
  const child = makeWindow()
  assert.equal(readLpExerciseParentContext(contextUrl, child, user), null)
  const original = { course: { id: 13, title: "Course" }, key: "13:0" }
  child.parent[LP_EXERCISE_CONTEXT_PROVIDER] = (source, url, identity) => {
    assert.equal(source, child)
    assert.equal(url, contextUrl)
    assert.deepEqual(identity, user)
    return original
  }
  const received = readLpExerciseParentContext(contextUrl, child, user)
  received.course.title = "Changed in child"
  assert.equal(original.course.title, "Course")
  assert.equal(readLpExerciseParentContext(contextUrl.replace("view_id=90", "view_id=0"), child, user), null)
  assert.equal(readLpExerciseParentContext(contextUrl.replace("/overview?", "/player?"), child, user), null)
  child.parent[LP_EXERCISE_CONTEXT_PROVIDER] = () => { throw new Error("Unavailable parent") }
  assert.equal(readLpExerciseParentContext(contextUrl, child, user), null)
})

test("groups and unknown identities cannot reuse the parent snapshot", () => {
  const groupUrl = contextUrl.replace("gid=0", "gid=9")
  const child = makeWindow({ parent: parentUrl.replace("gid=0", "gid=9"), url: groupUrl })
  child.parent[LP_EXERCISE_CONTEXT_PROVIDER] = () => { throw new Error("Must not call") }
  assert.equal(readLpExerciseParentContext(groupUrl, child, user), null)
  assert.equal(readLpExerciseParentContext(contextUrl, makeWindow(), null), null)
})

test("skips only the first load of the definitive read-only overview", () => {
  const seen = new WeakSet()
  const frame = { contentWindow: { location: { href: contextUrl } } }
  assert.equal(isInitialLpExerciseOverviewLoad(frame, contextUrl, origin, seen), true)
  assert.equal(isInitialLpExerciseOverviewLoad(frame, contextUrl, origin, seen), false)
  const provisional = contextUrl.replace("view_id=90", "view_id=0")
  assert.equal(isInitialLpExerciseOverviewLoad({ contentWindow: { location: { href: provisional } } }, provisional, origin, seen), false)
  const blank = { contentWindow: { location: { href: "about:blank" } } }
  assert.equal(isInitialLpExerciseOverviewLoad(blank, contextUrl, origin, seen), false)
  blank.contentWindow.location.href = contextUrl
  assert.equal(isInitialLpExerciseOverviewLoad(blank, contextUrl, origin, seen), true)
  const redirect = { contentWindow: { location: { href: `${origin}/login` } } }
  assert.equal(isInitialLpExerciseOverviewLoad(redirect, contextUrl, origin, seen), false)
  const external = { get contentWindow() { throw new Error("Cross-origin") } }
  assert.equal(isInitialLpExerciseOverviewLoad(external, contextUrl, origin, seen), false)
})

// Exercise the actual Pinia store bodies with small in-memory ref/service stubs.
// This deliberately verifies store state transitions, not Vue rendering or HTTP.
function storeHarness({ failedSettings = false, failedCourse = false, userInfo = user } = {}) {
  const security = { user: userInfo }
  const calls = { course: 0, settings: 0, session: 0 }
  const ref = (value) => ({ value })
  const defineStore = (_name, setup) => {
    let store
    return () => store ??= setup()
  }
  function loadStore(path, name, dependencies) {
    const code = source(path).replace(/^import .*\n/gm, "").replace(`export const ${name}`, `const ${name}`)
    return vm.runInNewContext(`${code}\n${name}()`, {
      defineStore, ref, courseContextKey, sameUserRoles, console: { error() {} }, ...dependencies,
    })
  }
  const settings = loadStore("assets/vue/store/courseSettingStore.js", "useCourseSettings", {
    platformConfigService: { async listCourseSettings() {
      calls.settings++
      if (failedSettings) throw new Error("Settings failure")
      return { settings: { show_course_in_user_language: "1" }, settings_by_category: { ai_helpers: {} } }
    } },
  })
  const course = loadStore("assets/vue/store/cidReq.js", "useCidReqStore", {
    useCourseSettings: () => settings,
    useSecurityStore: () => security,
    courseService: { async find(iri) {
      calls.course++
      if (failedCourse) throw new Error("Course failure")
      return { id: Number(iri.split("/").at(-1)), "@id": iri }
    } },
    sessionService: { async find(iri) {
      calls.session++
      return { id: Number(iri.split("/").at(-1)), "@id": iri }
    } },
  })
  return { course, settings, security, calls }
}

test("same-user, same-session snapshots restore without redundant requests", async () => {
  const parent = storeHarness()
  await parent.course.setCourseAndSessionById(13, 5)
  const snapshot = parent.course.getLoadedLpExerciseContext(13, 5)
  assert.ok(snapshot)
  const child = storeHarness()
  assert.equal(child.course.restoreLpExerciseContext(JSON.parse(JSON.stringify(snapshot)), 13, 5), true)
  assert.equal(child.course.course.value.id, 13)
  assert.equal(child.course.session.value.id, 5)
  assert.equal(child.settings.settings.value.show_course_in_user_language, "1")
  await child.course.setCourseAndSessionById(13, 5)
  assert.deepEqual(child.calls, { course: 0, settings: 0, session: 0 })
})

test("mismatched or invalid course snapshots do not hydrate partial state", async () => {
  const parent = storeHarness()
  await parent.course.setCourseAndSessionById(13, 5)
  assert.equal(parent.course.getLoadedLpExerciseContext(13, 6), null)
  assert.equal(parent.course.getLoadedLpExerciseContext(14, 5), null)
  const snapshot = parent.course.getLoadedLpExerciseContext(13, 5)
  const child = storeHarness()
  assert.equal(child.course.restoreLpExerciseContext(snapshot, 13, 6), false)
  assert.equal(child.course.restoreLpExerciseContext({ ...snapshot, courseSettings: { settings: [] } }, 13, 5), false)
  assert.equal(child.course.course.value, null)
  assert.equal(Object.keys(child.settings.settings.value).length, 0)
  await child.course.setCourseAndSessionById(13, 5)
  assert.deepEqual(child.calls, { course: 1, settings: 1, session: 1 })
})

test("failed loads, changed user or changed roles cannot be exported", async () => {
  for (const options of [{ failedSettings: true }, { failedCourse: true }]) {
    const parent = storeHarness(options)
    await parent.course.setCourseAndSessionById(13, 0)
    assert.equal(parent.course.getLoadedLpExerciseContext(13, 0), null)
  }
  const parent = storeHarness()
  await parent.course.setCourseAndSessionById(13, 0)
  assert.ok(parent.course.getLoadedLpExerciseContext(13, 0))
  parent.security.user = { ...user, id: 99 }
  assert.equal(parent.course.getLoadedLpExerciseContext(13, 0), null)
  parent.security.user = { ...user, roles: [...user.roles, "ROLE_ADMIN"] }
  assert.equal(parent.course.getLoadedLpExerciseContext(13, 0), null)
  parent.security.user = user
  parent.course.resetCid()
  assert.equal(parent.course.getLoadedLpExerciseContext(13, 0), null)
})

test("contextual roles published after the course loads do not block the export", async () => {
  // The router fetches the ROLE_CURRENT_COURSE_* roles only once the course has loaded.
  const parent = storeHarness({ userInfo: { id: 10, roles: ["ROLE_USER"] } })
  await parent.course.setCourseAndSessionById(13, 0)
  parent.security.user = user
  assert.ok(parent.course.getLoadedLpExerciseContext(13, 0))
})
