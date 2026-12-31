import fs from "node:fs"
import os from "node:os"
import path from "node:path"
import { expect, Page, Response, Route, test } from "@playwright/test"
import { createBdd, DataTable } from "playwright-bdd"

const { Given, When, Then, BeforeAll, AfterAll, Before, After } = createBdd()

// Not ported — new. specialCase1PlatformSettings.feature's own scenarios are
// far larger than anything else in this suite (dozens of settings toggles
// plus 41/12 extra-field creations each involving a full page navigation),
// and a real run confirmed even the FIRST two scenarios ("Initial platform
// searches and basic settings", "Add user extra fields") individually
// exceed this config's global 90s per-test timeout well before finishing —
// not a hung step, just genuinely more real work than any other single
// scenario in this suite does. `test.info().setTimeout()` (a real Playwright
// API, not a custom fixture) raises the CURRENT test's own timeout from
// inside a Before hook; scoping it to this file's own tag keeps every other
// feature's default 90s budget completely unchanged.
Before({ tags: "@long-scenario" }, async () => {
  test.info().setTimeout(15 * 60_000)
})

// Try-exercise scenarios walk 11 question types with a draft-save on every
// "Next question". CI spent the whole 90s budget still on question 10 with
// the Next button stuck on "Saving". Four minutes is enough for the saves
// without using the 15-minute specialCase1 budget.
Before({ tags: "@slow-scenario" }, async () => {
  test.info().setTimeout(4 * 60_000)
})

// File paths in .feature files are relative to the repo root, not to this
// steps file (inherited from Mink's `files_path`, which the old Behat config
// pointed at the repo root too). tests/playwright/steps -> repo root.
// Fixture files of our own live in tests/playwright/fixtures/.
const repoRoot = path.resolve(__dirname, "../../..")

// Ported from tests/behat/features/bootstrap/FeatureContext.php.
// "I am on"/"I fill in ... for ..."/"I press"/"I should see"/"I check"/
// "I fill in the following:" are all standard Mink/MinkContext steps in
// Behat (not custom code) — reimplemented here.

// Uses gotoReliably (defined further below) rather than a bare page.goto():
// a real CI failure in createUser.feature's "Create a HRM user" showed that
// a plain goto right after a settings form Save can lose a race against the
// Save's own still-settling POST-redirect-GET / Vue SPA re-navigation
// ("Navigation to .../user_add.php is interrupted by another navigation to
// .../search_settings?keyword=admins_can_set_users_pass"). That same race
// class is what gotoReliably was built for (adminSettings @settings hooks);
// every "I am on" is a candidate for it, not just those two call sites.
Given("I am on {string}", async ({ page }, path: string) => {
  await gotoReliably(page, path)
})

// Mink's "I am on the homepage" (MinkContext::iAmOnHomepage(), visits the
// base URL "/") — registration.feature is the first ported scenario to use
// it; every other ported file navigates to an explicit path instead.
Given("I am on the homepage", async ({ page }) => {
  await gotoReliably(page, "/")
})

// Ported from FeatureContext::iAmOnCourseXHomepage(): navigates via the
// legacy redirect entry point (cidReq resolves the course by its code, not
// its numeric id) and asserts no visible error, matching the original's own
// assertElementNotOnPage('.alert-danger') right after navigating.
// New — not ported. toolLp.feature's own scenarios navigate straight to
// `/main/lp/lp_controller.php?cid=3&action=...`, hardcoding the numeric
// course id. That id is only ever "3" by coincidence of a near-empty,
// freshly-seeded database (courses assigned sequentially from near-zero) —
// confirmed live on a long-lived shared dev box where "TEMP" had instead
// landed on id 36 (cid=3 there resolved to a real, unrelated, pre-existing
// French-language course, "Français pour débutants" — every subsequent tool
// label would have rendered in French, and a create/delete scenario would
// have mutated a real course's data instead of the disposable fixture).
// Resolves the course by CODE first (like "I am on course ... homepage"
// above), extracts the numeric id from the resulting `/course/<id>/home`
// URL, then reuses it for the legacy LP shim URL — portable across any
// database instead of assuming a specific numeric id.
Given(
  "I am on the learning path {string} page of course {string}",
  async ({ page }, action: string, courseCode: string) => {
    await gotoReliably(page, `/main/course_home/redirect.php?cidReq=${encodeURIComponent(courseCode)}`)
    const match = page.url().match(/\/course\/(\d+)\/home/)
    if (!match) {
      throw new Error(`Could not resolve the numeric course id for "${courseCode}" from ${page.url()}`)
    }
    await gotoReliably(page, `/main/lp/lp_controller.php?cid=${match[1]}&action=${encodeURIComponent(action)}`)
  },
)

Given("I am on course {string} homepage", async ({ page }, courseCode: string) => {
  // gotoReliably, not a bare page.goto(): a real CI failure in
  // translateHtmlFallback.feature showed this step racing the previous
  // course_add.php success redirect ("Navigation to .../redirect.php?cidReq=
  // TrHtmlDe is interrupted by another navigation to .../admin/course-list").
  await gotoReliably(page, `/main/course_home/redirect.php?cidReq=${encodeURIComponent(courseCode)}`)
  await expect(page.locator(".alert-danger:visible")).toHaveCount(0)
})

// Ported from FeatureContext::iAmOnCourseXHomepageInSessionY() — same
// redirect entry point, with the session name appended so the course loads
// in that session's context (sessionAccess.feature checks access is/isn't
// allowed depending on the visiting user's session subscription).
Given(
  "I am on course {string} homepage in session {string}",
  async ({ page }, courseCode: string, sessionName: string) => {
    await gotoReliably(
      page,
      `/main/course_home/redirect.php?cidReq=${encodeURIComponent(courseCode)}&session_name=${encodeURIComponent(sessionName)}`,
    )
    await expect(page.locator(".alert-danger:visible")).toHaveCount(0)
  },
)

// Ported from FeatureContext::iHaveAPublicPasswordProtectedCourse() /
// iAmOnTheModernHomepageOfCourse() / iShouldBeOnTheModernHomepageOfCourse()
// (added upstream by e56f09bb221, "Course: Fix password-protected course
// entry test" — a real fix, not just a test rewrite: CidReqListener now
// redirects an unauthorized visitor of a public+passworded course to
// set_temp_password.php via CourseAccessResolver::requiresRegistrationPassword()).
// A course code isn't resolvable to its numeric id from Gherkin alone (the
// modern course routes are id-based), so this map caches it exactly like the
// Behat original's own $courseIdsByCode, split into 3 composable steps here
// instead of one big custom step so the mundane form-filling in between
// (title/visual_code/visibility, then the registration password itself)
// reuses this file's existing generic "I fill in"/"I check the ... radio
// button"/"I press" steps rather than duplicating them in raw Playwright code.
const passwordProtectedCourseIds = new Map<string, number>()

Then("I resolve the numeric id of course {string}", async ({ page }, courseCode: string) => {
  await page.goto(`/courses/${encodeURIComponent(courseCode)}/index.php`)
  await page.waitForLoadState("domcontentloaded")
  const path = new URL(page.url()).pathname
  const match = path.match(/^\/course\/(\d+)\/home$/)
  if (!match) {
    throw new Error(`Could not resolve the modern course home URL for course ${courseCode} (got ${path}).`)
  }
  passwordProtectedCourseIds.set(courseCode, Number(match[1]))
})

function getResolvedCourseId(courseCode: string): number {
  const courseId = passwordProtectedCourseIds.get(courseCode)
  if (!courseId) {
    throw new Error(`No resolved course id is available for course ${courseCode}.`)
  }
  return courseId
}

// Not ported — new, for specialCase2TeacherTools.feature. That file creates
// its own throwaway course per scenario (TEMP/cid=3, which every OTHER
// course.feature-adjacent file assumes, doesn't exist on testparkur — the
// client platform this suite validates against — confirmed live: navigating
// there returned a real "Course does not exist" 404, not a stale-selector
// issue). course_add.php's own visual_code field is conditional on a
// platform setting (course.course_creation_form_hide_course_code) and isn't
// worth depending on either way, so this resolves the SAME numeric id every
// other course-code step needs, but from the course's searchable TITLE via
// the admin course list's own keyword filter instead of a known code —
// reusing the exact "keyword-filtered admin course list" technique already
// proven against this platform's pagination in specialCase1Sessions.feature.
// Reads the row's own router-link href directly (CourseList.vue's `:to="{
// name: 'CourseHome', params: { id: data.id } }"`) rather than clicking it —
// avoids the SPA client-side-navigation timing trap documented at the top of
// this file. Stored in the same map every other course-code-resolving step
// already reads from (getResolvedCourseId()), so those are reusable as-is
// once a course is resolved this way.
Then(
  "I resolve the numeric id of course {string} from the admin course list",
  async ({ page }, courseTitle: string) => {
    await gotoReliably(page, `/admin/course-list?keyword=${encodeURIComponent(courseTitle)}`)
    await page.waitForLoadState("networkidle")
    const href = await page.locator("a", { hasText: courseTitle }).first().getAttribute("href")
    const match = href?.match(/\/course\/(\d+)\/home/)
    if (!match) {
      throw new Error(
        `Could not resolve the numeric id of course "${courseTitle}" from the admin course list (href: ${href}).`,
      )
    }
    passwordProtectedCourseIds.set(courseTitle, Number(match[1]))
  },
)

// Not ported — new, companion to the fixed-title course-creation steps
// above. A literal, repeated title (e.g. "SpecialCase2 Teacher Tools
// Doodle") is fine for a single CI run, but re-running the SAME scenario
// against this shared, persistent dev box during test-writing itself (this
// suite's own normal iteration loop) leaves one same-titled leftover course
// PER RETRY — and the resolver above's own `.first()` match then silently
// grabs an OLDER course instead of the one this run just created. Confirmed
// live: a course from an earlier failed attempt already had the test learner
// subscribed, so the "no available users" the current run's own Subscribe
// view showed was completely correct for THAT (wrong) course — not a
// stale-response race, despite looking exactly like the one documented at
// length in toolUsers.feature. A course-scoped survey_code/survey_title
// already gets a real Date.now()-based unique value for the same reason;
// this does the same for the course's own title, remembering the exact
// string so a companion step can resolve it without repeating it verbatim
// in Gherkin (which would defeat the point — the value has to be unpredictable).
let lastUniqueCourseTitle: string | null = null

When(
  "I fill in {string} with a unique course title prefixed {string}",
  async ({ page }, field: string, prefix: string) => {
    lastUniqueCourseTitle = `${prefix}${Date.now() % 1_000_000}`
    await fillReliably(await resolveField(page, field), lastUniqueCourseTitle)
  },
)

Then("I resolve the numeric id of the just-created course from the admin course list", async ({ page }) => {
  if (!lastUniqueCourseTitle) {
    throw new Error('No unique course title on record — run "I fill in ... with a unique course title ..." first.')
  }
  await gotoReliably(page, `/admin/course-list?keyword=${encodeURIComponent(lastUniqueCourseTitle)}`)
  await page.waitForLoadState("networkidle")
  const href = await page.locator("a", { hasText: lastUniqueCourseTitle }).first().getAttribute("href")
  const match = href?.match(/\/course\/(\d+)\/home/)
  if (!match) {
    throw new Error(
      `Could not resolve the numeric id of course "${lastUniqueCourseTitle}" from the admin course list (href: ${href}).`,
    )
  }
  passwordProtectedCourseIds.set("CURRENT", Number(match[1]))
})

// Not ported — new, teardown counterpart to the two steps above. The exact
// generated title isn't available to plain Gherkin text (that's the whole
// point of it being unpredictable — see the comment on lastUniqueCourseTitle),
// so this does the full keyword-filtered-list -> delete-icon -> confirm ->
// verify-gone sequence internally, the same sequence specialCase1Sessions.
// feature's own teardown scenario already uses for its own known-literal
// course titles ("/admin/course-list?keyword=...", "[title='Delete']" icon,
// "Yes").
Then("I delete the just-created course", async ({ page }) => {
  if (!lastUniqueCourseTitle) {
    throw new Error('No unique course title on record — run "I fill in ... with a unique course title ..." first.')
  }
  const title = lastUniqueCourseTitle
  await gotoReliably(page, `/admin/course-list?keyword=${encodeURIComponent(title)}`)
  await page.waitForLoadState("networkidle")
  page.once("dialog", (dialog) => dialog.accept().catch(() => {}))
  const row = page.locator("tr").filter({ has: page.getByText(title, { exact: true }) })
  await row.locator("[title='Delete']").first().click()
  await pressButton(page, "Yes")
  await page.waitForLoadState("networkidle")
  await expect(page.getByText(title, { exact: true })).toHaveCount(0)
})

// Not ported — new, companion to the step above and to the existing
// "... with the resolved user id" placeholder-substitution pattern
// (USER_ID). Lets a scenario address a legacy page by cid once the course
// has been resolved by title, without a dedicated step per legacy page.
Given(
  "I am on {string} with the numeric id of course {string}",
  async ({ page }, pathTemplate: string, courseTitle: string) => {
    await gotoReliably(page, pathTemplate.replace("COURSE_ID", String(getResolvedCourseId(courseTitle))))
  },
)

Given("I am on the course settings page of course {string}", async ({ page }, courseCode: string) => {
  await gotoReliably(page, `/main/course_info/infocours.php?cid=${getResolvedCourseId(courseCode)}`)
  await page.waitForLoadState("domcontentloaded")
})

/**
 * Resolves the id and the resource node of a course from its code. Vue course tools are addressed
 * by the course's resource node, which a course code alone does not give: resolve the id the same
 * way as "I resolve the numeric id of course", then read the node from the course API.
 */
async function resolveCourseNode(page: Page, courseCode: string): Promise<{ courseId: number; nodeId: number }> {
  await page.goto(`/courses/${encodeURIComponent(courseCode)}/index.php`)
  await page.waitForLoadState("domcontentloaded")
  const match = new URL(page.url()).pathname.match(/^\/course\/(\d+)\/home$/)
  if (!match) {
    throw new Error(`Could not resolve the course home URL for course ${courseCode} (got ${page.url()}).`)
  }
  const courseId = Number(match[1])
  const response = await page.request.get(`/api/courses/${courseId}`, { headers: { Accept: "application/json" } })
  const nodeId = Number((await response.json())?.resourceNode?.id || 0)
  if (!nodeId) {
    throw new Error(`Could not resolve the resource node of course ${courseCode}.`)
  }

  return { courseId, nodeId }
}

Given("I am on the settings form of course {string}", async ({ page }, courseCode: string) => {
  const { courseId, nodeId } = await resolveCourseNode(page, courseCode)
  await gotoReliably(page, `/resources/course-settings/${nodeId}/?cid=${courseId}&sid=0&gid=0`)
  await page.waitForLoadState("domcontentloaded")
})

// The Vue group tool (/resources/course-users/:node/groups). The legacy group pages only redirect there.
Given("I am on the groups tool of course {string}", async ({ page }, courseCode: string) => {
  const { courseId, nodeId } = await resolveCourseNode(page, courseCode)
  await gotoReliably(page, `/resources/course-users/${nodeId}/groups?cid=${courseId}&sid=0&gid=0`)
  await page.waitForLoadState("domcontentloaded")
})

Given("I am on the modern homepage of course {string}", async ({ page }, courseCode: string) => {
  await gotoReliably(page, `/course/${getResolvedCourseId(courseCode)}/home?sid=0&gid=0`)
  await page.waitForLoadState("domcontentloaded")
})

Then("I should be on the modern homepage of course {string}", async ({ page }, courseCode: string) => {
  const expectedPath = `/course/${getResolvedCourseId(courseCode)}/home`
  await expect(page).toHaveURL(new RegExp(`${expectedPath.replace(/\//g, "\\/")}(?:[/?#]|$)`))
})

// Ported from FeatureContext::iAmLoggedAs() / iAmAPlatformAdministrator() /
// iAmATeacher() / iAmAStudent() / iAmAnHR() / iAmAStudentBoss() /
// iAmAnInvitee(): each fixed test account uses its own username as both
// login and password, and all six "I am a ..." steps are thin wrappers
// around the same login flow, keyed by username. Doesn't reuse resolveField
// (defined further below) because the login form's fields are known and
// fixed here, not table/option-driven like the rest of the file's steps.
//
// iAmLoggedAs() itself waits (waitForThePageToBeLoaded(), an 8s sleep) right
// after pressing "Sign in", before returning control to the caller — its
// absence on a first pass here is what broke adminFillUsers.feature's first
// scenario: without it, the very next step (navigating straight to
// filler.php?fill=users) could fire before the session cookie from the
// login redirect was actually set, so the app bounced it back to the login
// page as unauthenticated. A follow-up fix added waitForLoadState
// ("networkidle") here, which was NOT enough on its own — the app has
// background polling (notifications, chat presence, same kind of thing
// DockedChat.vue does) that can make "network idle for 500ms" resolve on a
// brief lull before the actual post-login redirect lands, rather than after
// it. Waiting for the browser to actually leave /login is the deterministic
// signal that matters (session cookie is set by then). A trailing
// networkidle after that was later dropped: it added multi-second cost on
// every login (the bulk of "Create a HRM user"'s ~35s wall time) without
// buying reliability, because background polling means networkidle is neither
// a fast nor a trustworthy "page is ready" signal on this app. Downstream
// steps' own locator auto-wait / explicit "wait for the page..." covers
// destination-page readiness.
// Clears the terms-and-conditions interstitial if a login landed on it.
//
// The "Registration > Enable terms and conditions" platform setting
// (public/main/auth/tc.php) defaults OFF, so this is a no-op almost always. It
// matters because specialCase1PlatformSettings turns it ON partway through its
// own run, and every LATER login in the suite then lands here instead of its
// normal destination — a login that genuinely succeeded but stopped one page
// short. Left unhandled, the symptom appears much later and looks unrelated:
// subsequent navigations bounce to /login?redirect=... with "You are not allowed
// to see this page".
//
// Extracted into a helper so it can be called at BOTH points in loginAs() that
// need it — before the logout-link assertion (where it is load-bearing, since
// tc.php has no logout link) and again after the post-login navigation settles.
// Duplicating the block instead would invite the two copies to drift.
async function acceptTermsInterstitialIfPresent(page: Page): Promise<void> {
  // Detect by URL **or** by the presence of the accept control. URL alone is not
  // enough: a redirect chain into tc.php can still be in flight when this runs,
  // so page.url() may report the previous page (proven — see the call log quoted
  // at the call site). Checking the DOM as well makes the detection independent
  // of whether navigation has settled.
  const acceptButton = page.locator('button:has-text("Accept Terms and Conditions")')
  const onInterstitial =
    page.url().includes("/main/auth/tc.php") ||
    (await acceptButton
      .first()
      .isVisible()
      .catch(() => false))
  if (!onInterstitial) {
    return
  }
  // registration.hide_legal_accept_checkbox=Yes makes ChamiloHelper::displayLegalTermsPage()
  // render legal_accept as <input type="hidden" value="1"> instead of a real checkbox (already
  // implicitly accepted) — real CI failure: specialCase1PlatformSettings.feature's "Add minimal
  // session extra fields" turns this setting ON mid-scenario, then a later login (studentone)
  // lands on this same tc.php interstitial and .check() threw "Not a checkbox or radio button"
  // on the now-hidden field. Only check() it when it's actually a checkbox.
  const legalAccept = page.locator('input[name="legal_accept"]')
  if ("checkbox" === (await legalAccept.getAttribute("type").catch(() => null))) {
    await legalAccept.check().catch(() => {})
  }
  await page
    .locator('button:has-text("Accept Terms and Conditions"), input[type="submit"]')
    .first()
    .click({ timeout: 15_000 })
    .catch(() => {})
  await page.waitForLoadState("domcontentloaded")
}

async function loginAs(page: Page, username: string, password: string = username) {
  // Real CI failure: admin/fileIntegrity.feature's "Non-administrators
  // cannot access ..." scenario has a Background that logs in as admin,
  // then the scenario itself switches to "I am a student" — logging in as
  // one user and then a DIFFERENT one within the same browser context,
  // with no explicit logout step of its own in between (unlike toolGroup.
  // feature's "I am not logged" -> "I am logged as 'acostea'" pattern
  // below, which already handles this explicitly). Confirmed live:
  // navigating to /login while already authenticated redirects straight to
  // /home without ever rendering the login form, so #login never appears
  // and the fill() below hangs for the rest of the test timeout.
  //
  // Only logging out when actually still authenticated (rather than
  // unconditionally, as a first version of this fix did) matters: a real CI
  // failure showed that unconditional extra round-trip shifting the timing
  // of the ALREADY-delicate session-establishment race documented below
  // (toolGroup.feature's own scenarios, which already do their own explicit
  // "I am not logged" first) — the redundant second logout added just
  // enough extra delay/variance to make that pre-existing race resurface.
  // Checking whether #login actually rendered costs nothing extra in the
  // overwhelmingly common case (a fresh, already-logged-out context, or a
  // file that already logs out explicitly like toolGroup.feature) and only
  // pays the logout+retry cost in the genuine cross-login-call case this
  // fix targets.
  // Decide whether a previous session is still active WITHOUT racing the DOM.
  //
  // The previous approach (kept in history above) navigated to /login first and
  // then raced `#login` becoming visible against `a[href="/logout"]` becoming
  // visible, treating whichever won as the truth. That race is genuinely
  // unwinnable: on an authenticated visit /login renders the login form for a
  // moment and only THEN gets replaced by the SPA's redirect to /home, so the
  // form frequently wins the race even though a session is active. The
  // logout branch is then skipped, `expect(#login).toBeVisible()` passes on
  // that same flash, and the very next `fill()` finds the node detached —
  // reproduced locally and identically to CI by running all of
  // tests/playwright/features/admin/ in order: the three admin scenarios in
  // fileIntegrity.feature leave a session behind, and its fourth scenario
  // ("Given I am a student") then died on
  // `locator.fill: Timeout 10000ms exceeded waiting for locator('#login')`.
  // Run alone, the same scenario passes, which is why this only ever showed up
  // in full-suite runs.
  //
  // /account/home is an authoritative, non-racy signal instead: it answers 200
  // for everyone, embeds `"username":"<current user>"` when a session exists,
  // and contains NO such marker at all when anonymous (all verified live).
  // Probing it before touching /login means the logout decision is made from
  // server state rather than from whatever the SPA happens to be painting.
  // TRI-STATE on purpose: "authenticated as X" / "definitely anonymous" /
  // "could not tell". The first version of this returned `string | null` and so
  // collapsed the last two into null — and that collapse is exactly how this
  // step failed in CI on 2026-08-26 (specialCase1PlatformSettings, twice in one
  // run). If the probe request throws, answers non-2xx, or returns a body
  // without the marker, "I could not determine the session state" was reported
  // as "there is no session". The logout was then skipped even though a session
  // WAS live, /login redirected straight to /home, `#login` never rendered, and
  // the failure surfaced 15s later as `expect(locator('#login')).toBeVisible()
  // failed — element(s) not found` with a page snapshot showing the fully
  // authenticated dashboard.
  //
  // Guessing "anonymous" is the DANGEROUS guess: it skips a logout that was
  // needed. Guessing "logged in" merely costs one harmless /logout round trip
  // (logout while anonymous just redirects). So unknown must resolve toward
  // logging out, never away from it.
  type AuthProbe = { state: "authenticated"; username: string } | { state: "anonymous" } | { state: "unknown" }

  const probeAuth = async (): Promise<AuthProbe> => {
    const response = await page.request.get("/account/home").catch(() => null)
    if (!response || !response.ok()) {
      return { state: "unknown" }
    }
    const body = await response.text().catch(() => null)
    if (null === body) {
      return { state: "unknown" }
    }
    const match = body.match(/"username":"([^"]+)"/)
    return match ? { state: "authenticated", username: match[1] } : { state: "anonymous" }
  }

  const authenticatedUsername = async (): Promise<string | null> => {
    const probe = await probeAuth()
    return "authenticated" === probe.state ? probe.username : null
  }

  // Still conditional, not unconditional: an earlier fix established that an
  // unconditional extra logout round trip perturbs the delicate
  // session-establishment timing for files that already log out explicitly
  // (toolGroup.feature). This keeps that property — the logout only happens
  // when a session genuinely exists — while no longer depending on the flash.
  // "not definitely anonymous", NOT "definitely authenticated" — see probeAuth().
  // Only a positive anonymous answer earns the skip; unknown takes the logout.
  if ("anonymous" !== (await probeAuth()).state) {
    await page.goto("/logout")
  }
  await page.goto("/login")
  await page.waitForLoadState("domcontentloaded")
  // ":visible", not a bare "#login": some installs (confirmed live on
  // testparkur.beeznest.com) render a portal-style /login homepage with a
  // second, hidden login form sharing the same id (a sidebar "Login" nav
  // widget) alongside the real one. A bare "#login" then resolves to 2
  // elements and every strict-mode locator call below (toBeVisible/fill)
  // throws "strict mode violation" before ever reaching the real form.
  const loginField = page.locator("#login:visible")

  // Self-heal the one failure this step cannot otherwise recover from: the login
  // form is absent because we are still logged in, so /login bounced to /home.
  // The tri-state probe above makes that far less likely, but it cannot be
  // airtight — the session can also be established by something other than this
  // step. Rather than spending the full 15s assertion budget to then report
  // "element(s) not found" (which reads as "the login page is broken" and sent
  // this investigation looking at the wrong thing entirely), check for the
  // tell-tale signature and fix it in place.
  //
  // Cheap by construction: the extra probe only runs when #login is genuinely
  // missing after a short wait, so the healthy path is unaffected.
  if (!(await loginField.isVisible().catch(() => false))) {
    const stillLoggedIn = await page
      .locator('a[href="/logout"]')
      .isVisible()
      .catch(() => false)
    if (stillLoggedIn) {
      await page.goto("/logout")
      await page.goto("/login")
      await page.waitForLoadState("domcontentloaded")
    }
  }

  await expect(loginField).toBeVisible({ timeout: 15_000 })
  await loginField.fill(username, { timeout: 10_000 })
  await page.locator("#password:visible").fill(password, { timeout: 10_000 })
  // Scope to the login form. A broader `button:has-text('Sign in')` can race
  // a SPA redirect after fill: the form is already gone, click() then waits
  // the rest of the test timeout for a Sign in button that will never return
  // (webserverLoad's non-admin scenario: snapshot already showed Sign out).
  // ":visible" for the same duplicate-form reason as loginField above — the
  // hidden form has its own submit button too.
  const signIn = page.locator("form.login-section__form button[type='submit']:visible")
  if (await signIn.isVisible().catch(() => false)) {
    await signIn.click({ timeout: 15_000 }).catch(() => {})
  }
  // The terms-and-conditions interstitial MUST be cleared here — before the
  // logout-link assertion below, not after it.
  //
  // It used to sit ~40 lines further down, which made it dead code in exactly
  // the situation it was written for: tc.php carries NO `a[href="/logout"]`, so
  // whenever a login landed on the interstitial the assertion below burned its
  // full 25s and threw, and control never reached the handler. The failure then
  // read as "login produced no session" when the truth was "login succeeded and
  // stopped on an interstitial".
  //
  // Cost of getting this order wrong, measured: specialCase1PlatformSettings
  // enables "Registration > Enable terms and conditions" partway through its own
  // run, so every LATER login in that file hit this. On 2026-08-26 that was one
  // hard failure plus one flaky in CI, and locally it reproduced as scenario 2
  // flaky + scenario 4 failed — all four with the same signature
  // (`a[href="/logout"]` not found, call log showing a pending navigation to
  // /main/auth/tc.php).
  // Wait for whichever of the TWO possible post-login outcomes materialises,
  // rather than assuming it is the normal one. A point-in-time
  // `page.url().includes("/main/auth/tc.php")` check cannot do this and a first
  // attempt at exactly that failed: the observed call log was
  //
  //   waiting for ".../main/auth/tc.php?return=%2Fsessions" navigation to finish...
  //   navigated to ".../login"
  //
  // i.e. the redirect chain to the interstitial was still IN FLIGHT, so the URL
  // did not read as tc.php yet, the check returned early, and the logout-link
  // assertion then sat for 25s while the browser navigated somewhere that has no
  // logout link. Racing the two DOM outcomes has no such window — whichever
  // lands first wins, and neither needs the URL to have settled.
  const logoutLink = page.locator('a[href="/logout"]')
  const termsControl = page
    .locator('button:has-text("Accept Terms and Conditions"), input[name="legal_accept"]')
    .first()
  await Promise.race([
    logoutLink.waitFor({ state: "visible", timeout: 25_000 }).catch(() => {}),
    termsControl.waitFor({ state: "visible", timeout: 25_000 }).catch(() => {}),
  ])
  await acceptTermsInterstitialIfPresent(page)

  // Do not waitForURL({ waitUntil: "load" }): SPA login never fires load, and
  // that hung the full test timeout. Do not use "commit" either: a CI run
  // continued before the session cookie was stored, then the next navigation
  // showed "Your session details have been lost, please login again." and
  // every subsequent Save/settings step failed. The logout link only renders
  // after the login XHR has been handled (Set-Cookie included).
  await expect(logoutLink).toBeVisible({ timeout: 25_000 })
  // Real CI failure: toolGroup.feature's "Create an announcement as acostea
  // ..." scenario does "I am not logged" -> "I am logged as 'acostea'" ->
  // immediately navigates to group.php, which then rendered with a genuine
  // PHP warning ("Trying to access array offset on false" in
  // groupmanager.lib.php's processGroups(), where api_get_user_info()
  // returned false) — the server-side session wasn't fully established yet
  // for this brand-new login by the time the very next request landed,
  // leaving the group list broken for that one render (confirmed via the
  // provisioning log; the page snapshot at failure time showed an
  // anonymous/logged-out-looking page). `waitForURL` only confirms the
  // browser left /login, not that the landing page (and whatever it fires
  // on mount) has settled — same root class of "acted too fast right after
  // a redirect" issue gotoReliably() already hardens against elsewhere, just
  // session-establishment instead of navigation-interruption. Waiting for
  // the landing page's own load state gives that a moment to finish first.
  await page.waitForLoadState("domcontentloaded")

  // Not a normal-path concern — defensive only. Real CI failure this session
  // (toolExerciseTeacher.feature's "Try exercise", reproduced live via a
  // direct check): the "Registration > Enable terms and conditions" platform
  // setting (public/main/auth/tc.php) defaults OFF, but was found transiently
  // ON on this shared box mid-run — some OTHER concurrent feature file's own
  // test toggles it and had not yet restored it. Any login lands on tc.php
  // instead of its normal destination while that setting is on, and every
  // subsequent navigation in the scenario bounces to /login?redirect=...
  // instead ("You are not allowed to see this page..."), which is what
  // actually broke: the login step itself never threw (it did leave /login),
  // so the failure only surfaced several steps later as an unrelated-looking
  // timeout. Confirmed transient, not this file's own bug: the exact same
  // login moments later (setting back off, presumably that other file's own
  // teardown having run by then) landed on the normal destination with no
  // special handling needed. Since concurrent worker execution is a real,
  // supported mode for this suite (not a hypothetical), accepting the
  // interstitial here — a no-op the overwhelming rest of the time, when the
  // setting is off and tc.php never appears — is cheap insurance against the
  // same contamination hitting some other file's login next.
  // Second call, deliberately. The one that matters is BEFORE the logout-link
  // assertion above; this one catches an interstitial that appears only after
  // the post-login navigation settles. Both are no-ops when the setting is off.
  await acceptTermsInterstitialIfPresent(page)

  // Verify WHICH user we ended up as, not merely that *a* session exists.
  //
  // Real CI failure that forced this (admin/fileIntegrity.feature's
  // "Non-administrators cannot access the file integrity page"): the scenario
  // is only "Given I am a student" + open /admin/security/file-integrity +
  // assert "Run a scan now" is absent, and it FAILED with the admin page fully
  // rendered. Verified live that the application itself is correct — logging
  // in as acostea and opening that URL redirects to / and never renders "Run a
  // scan now", while admin stays and does — so the only way that assertion can
  // fail is if the browser was still authenticated as the PREVIOUS user
  // (admin) when it got there. It also passes in isolation, which is exactly
  // the signature of leaked session state rather than a selector bug.
  //
  // Every success signal above is satisfied by a pre-existing session: the
  // final `a[href="/logout"]` check just means "somebody is logged in", and
  // the sign-in click is both conditional (`isVisible()`, a one-shot check)
  // and has its errors swallowed (`.catch(() => {})`) — so if the form never
  // submitted, nothing above notices and this function returns "success" while
  // still being the old user. That is a silent wrong-user run, which is worse
  // than a failure because it produces a confident, wrong assertion result.
  //
  // /account/home is served for every authenticated user (checked live for
  // admin, acostea, mmosquera, ptook, abaggins and bproudfoot: all 200) and
  // its HTML embeds the CURRENT user as `"username":"<name>"` — confirmed
  // discriminating in both directions (as acostea the page contains
  // "username":"acostea" and NOT "username":"admin", and vice versa). Cheaper
  // and far more stable than scraping a display name out of the header, which
  // would need a username -> full-name map per fixture.
  //
  // On mismatch, retry the whole login once through a real logout before
  // giving up: the observed cause is a stale session that a single
  // logout+login round trip clears. Failing loudly on the second attempt is
  // still strictly better than today's silent wrong-user behaviour.
  const currentUserIs = async (expected: string): Promise<boolean> => {
    const response = await page.request.get("/account/home").catch(() => null)
    if (!response || !response.ok()) {
      // Never let this guard itself become a new failure mode: if the probe
      // cannot run, fall through and let the scenario's own steps decide.
      return true
    }
    return (await response.text()).includes(`"username":"${expected}"`)
  }

  if (!(await currentUserIs(username))) {
    await page.goto("/logout")
    await page.goto("/login")
    await page.waitForLoadState("domcontentloaded")
    await expect(loginField).toBeVisible({ timeout: 15_000 })
    await loginField.fill(username, { timeout: 10_000 })
    await page.locator("#password:visible").fill(password, { timeout: 10_000 })
    await page.locator("form.login-section__form button[type='submit']:visible").click({ timeout: 15_000 })
    // Same two-outcome race + interstitial accept as the primary path above.
    // This retry branch is a near-duplicate of that flow and originally omitted
    // the T&C handling, which is where the failure moved to once the primary
    // path was fixed: with terms enabled mid-run, BOTH logins land on tc.php, so
    // fixing only the first just relocated the 25s timeout a few lines down.
    await Promise.race([
      logoutLink.waitFor({ state: "visible", timeout: 25_000 }).catch(() => {}),
      termsControl.waitFor({ state: "visible", timeout: 25_000 }).catch(() => {}),
    ])
    await acceptTermsInterstitialIfPresent(page)
    await expect(logoutLink).toBeVisible({ timeout: 25_000 })
    if (!(await currentUserIs(username))) {
      throw new Error(
        `loginAs("${username}") finished while authenticated as a different user. ` +
          "The login form did not take effect and a previous session is still active.",
      )
    }
  }
}

Given("I am a platform administrator", async ({ page }) => {
  const username = process.env.PLAYWRIGHT_ADMIN_USERNAME || "admin"
  const password = process.env.PLAYWRIGHT_ADMIN_PASSWORD || username
  await loginAs(page, username, password)
})

Given("I am a teacher", async ({ page }) => {
  await loginAs(page, "mmosquera")
})

Given("I am a student", async ({ page }) => {
  await loginAs(page, "acostea")
})

Given("I am an HR manager", async ({ page }) => {
  await loginAs(page, "ptook")
})

Given("I am a student boss", async ({ page }) => {
  await loginAs(page, "abaggins")
})

Given("I am an invitee", async ({ page }) => {
  await loginAs(page, "bproudfoot")
})

// Ported from FeatureContext::iAmLoggedAs() — same login flow as the fixed
// "I am a ..." steps above, but for an arbitrary username (createUser.feature
// logs in as a user it just created, e.g. "hrm", not one of the fixed roles).
Given("I am logged as {string}", async ({ page }, username: string) => {
  await loginAs(page, username)
})

// Not ported — new, per this file's own guidance ("Add a new named step ...
// whenever a test user with non-standard credentials is needed"):
// specialCase2TutorWorkflow.feature's tuteur_fr/tuteur_en accounts are
// created with an explicit password (Chamilo's "Set password manually"
// admin-add flow), not the username-as-password convention every other
// fixed/created test user in this suite relies on.
Given("I am logged as {string} with password {string}", async ({ page }, username: string, password: string) => {
  await loginAs(page, username, password)
})

// Ported from FeatureContext::iAmNotLogged() — just visits /logout.
// gotoReliably() (not a plain page.goto()) since specialCase1PlatformSettings.
// feature's dense "Save a setting -> immediately switch user" pattern hit
// the exact same "Navigation to '/logout' is interrupted by another
// navigation to '.../search_settings?keyword=...'" race gotoReliably() was
// already built to absorb for "I am on ..." (see its own comment above) —
// a settings Save's redirect was still lagging when this step fired right
// after it. Confirmed live this was a genuine race, not a hung step: the
// interrupted navigation's target was the PREVIOUS step's own page, not a
// bug in "I am not logged" itself.
//
// The logout is verified, not assumed: a CI trace of specialCase1PlatformSettings showed
// /logout answering 302 without invalidating the session (no cookie rotation) while the
// settings page's own SPA requests were still in flight, so the next "/home" rendered the
// admin dashboard and "Then I should see 'Sign up'" failed. /account/home embeds
// `"username":"..."` only for an authenticated session (see loginAs()), so retry until it
// stops doing so.
Given("I am not logged", async ({ page }) => {
  for (let attempt = 1; attempt <= 5; attempt++) {
    await gotoReliably(page, "/logout")
    await page.waitForLoadState("load").catch(() => {})
    const response = await page.request.get("/account/home").catch(() => null)
    const body = response && response.ok() ? await response.text().catch(() => "") : ""
    if (!/"username":"[^"]+"/.test(body)) {
      return
    }
    await page.waitForTimeout(1000)
  }
  throw new Error('Still authenticated after 5 "/logout" attempts.')
})

// Mink's fillField/checkField both resolve a field by id, then name, then
// label text (in that order) — which is why Gherkin locators like "login"
// have always worked here without anyone needing to know whether that's
// actually an `id` or a `name` attribute (e.g. assets/vue/components/Login.vue
// uses id="login" with no name attribute at all, while the install wizard's
// PrimeVue-based fields use name="..." — see below). Mirror that same
// id -> name -> label fallback for both fill and check so these steps keep
// working regardless of which attribute a given form happens to use.
//
// `:visible` is only a tie-breaker for genuine ambiguity, never a blanket
// requirement — two opposite real cases have shown up so far:
//   - PrimeVue form fields (e.g. the install wizard's database step) render
//     a hidden proxy <input type="hidden" name="dbNameForm"> kept in sync
//     alongside the actual visible <input name="dbNameForm"
//     input-id="dbNameForm">, so a plain [name="..."] locator matches BOTH
//     and Playwright's strict mode rightly refuses to guess — :visible
//     disambiguates correctly here.
//   - PrimeVue's <Select> component (e.g. adminSettings.feature's platform
//     settings dropdowns) is the opposite: it renders a real, SINGLE native
//     <select id="form_x" class="p-select ...">, deliberately hidden via
//     CSS, with a separate custom-styled widget handling the visible
//     interaction. Requiring :visible here would wrongly exclude the one
//     correct element — but selectOption() (unlike .fill()/.click()) works
//     directly on the underlying <select> regardless of visibility, since
//     it doesn't simulate a real pointer interaction.
// So: use a plain id/name match first; only add :visible when that match is
// ambiguous (count > 1), to break the tie in favor of the real one.
//
// Only attempt the bare `#field` selector when `field` is actually shaped
// like a valid id (a real CSS bug, not a hypothetical): createUser.feature
// needed to target user_add.php's "roles" multi-select by its real `name`
// attribute, "roles[]" (see the name-tier comment on FormValidator's select
// rendering below) — `#roles[]` is not valid CSS (unescaped brackets), and
// page.locator() throws a SyntaxError immediately instead of just finding
// zero matches, crashing every step that ever resolves a field whose only
// valid attribute is a bracketed multi-select name.
const looksLikeIdentifier = (value: string) => /^[\w-]+$/.test(value)

// The installer writes the default AccessUrl as http://localhost/ (the host
// the web installer itself was browsed on — CI's Apache ServerName, and
// a typical first-run). Admins then change that row to the real public URL.
// Tests that assert the URL as it appears on /admin/urls must follow the
// same rule: the displayed value is whatever we store, not the browser's
// current host. Derived from BASE_URL (CI: http://localhost, config default:
// http://my.chamilo.net, local playwright.chamilo.net override) so one
// assertion works in every environment.
function currentSiteAccessUrl(): string {
  const base = process.env.BASE_URL || "http://my.chamilo.net"
  return `${base.replace(/\/+$/, "")}/`
}

const escapeRegExp = (value: string) => value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")

// Bounded grace period before a tier's .count() snapshot, mirroring
// pressButton()'s isSoonVisible() below for the same reason: a plain
// .count() is an instant, non-retrying read of the CURRENT DOM. On a page
// whose form renders asynchronously (e.g. TicketCreateView.vue's
// onMounted(() => loadForm())), a fill attempt that starts before that
// request resolves can see 0 matches for BOTH the id and name tiers — not
// because the field doesn't exist under that identifier, but because it
// simply hasn't rendered yet — and permanently commit to the getByLabel()
// fallback below, which then hangs for the full test timeout if the visible
// label text doesn't happen to exact-match the identifier too. Real failure:
// ticket.feature's "Create a ticket" hung 90s on
// getByLabel('subject', { exact: true }) because BaseInputText's real
// name="subject" attribute hadn't rendered yet when this ran.
async function resolveField(page: Page, field: string) {
  const byId = looksLikeIdentifier(field) ? page.locator(`#${field}`) : null
  const byName = page.locator(`[name="${field}"]`)

  // Wait for whichever tier attaches first, instead of the old sequential
  // id-then-name grace periods. Real CI failures: group_creation.php's row
  // inputs (name="group_0_name", NO matching id — public/main/group/
  // group_creation.php) and the forum reply form's post_title field (same
  // name-only shape) each used to burn the full 5000ms id-tier wait — twice
  // per "I fill in the following:" table row (once per pass) — before ever
  // falling back to the [name=...] tier that actually matches. That alone
  // ate 50s+ of the 90s test timeout on toolGroup's "Create 5 groups" before
  // it ever reached the category selects, cascading into ~20 dependent
  // scenarios that all depend on those groups existing. Racing both tiers
  // means a name-only field resolves as fast as the name tier alone would,
  // while a genuinely id-only field is unaffected (id tier still wins the
  // race on its own).
  await Promise.race(
    [
      byId
        ?.first()
        .waitFor({ state: "attached", timeout: 5000 })
        .catch(() => {}),
      byName
        .first()
        .waitFor({ state: "attached", timeout: 5000 })
        .catch(() => {}),
    ].filter(Boolean),
  )

  if (byId) {
    const idCount = await byId.count()
    if (idCount === 1) return byId
    if (idCount > 1) {
      const visibleById = page.locator(`#${field}:visible`)
      if (await visibleById.count()) return visibleById
    }
  }

  const nameCount = await byName.count()
  if (nameCount === 1) return byName
  if (nameCount > 1) {
    const visibleByName = page.locator(`[name="${field}"]:visible`)
    if (await visibleByName.count()) return visibleByName
  }

  // {exact: true}: getByLabel() defaults to a case-insensitive SUBSTRING
  // match, which silently matches an unrelated field when the intended one
  // genuinely doesn't exist. Real CI failure: createUser.feature filling
  // "password" on user_add.php when `security.admins_can_set_users_pass` is
  // off (the fresh-install default) — the whole password field/group never
  // renders, but getByLabel('password') still matched an unrelated, hidden
  // extra field ("Moodle password", id="extra_moodle_password", tucked
  // inside the collapsed advanced-settings panel) and hung retrying an
  // interaction with a permanently-invisible element for the full test
  // timeout. Same substring-match trap already documented for
  // page.getByText() in course.feature's "TEMP"/"template" gotcha, just on
  // the fill side instead of the assertion side — exact matching makes a
  // genuinely-missing field fail fast and clearly instead of silently
  // latching onto the wrong one.
  //
  // A plain `{ exact: true }` string still isn't enough, though: BaseInputText
  // /BaseInputTextWithVuelidate render a required field's label as "* Title",
  // not "Title" (labelWithRequiredIfNeeded() prepends "* "), so an exact
  // match against the bare field name can never succeed for any required
  // field — not "close enough to eventually match once it renders", but a
  // permanent mismatch that hangs for the rest of the test's timeout. Real CI
  // failure: toolDocument.feature's document-edit form (UpdateFile.vue via
  // FormNewDocument.vue, "title" is vuelidate `required`) fetches the
  // existing document over the network before rendering, so its #title/
  // [name] tiers above can genuinely still be unattached once this fallback
  // is reached — and from there `getByLabel("title", { exact: true })` could
  // never match "* Title" no matter how much longer it waited. The regex
  // keeps the same whole-string precision (no accidental "Moodle password"
  // -style substring matches) while tolerating an optional leading "* ".
  //
  // Needs `\s*` on BOTH sides of the optional star, not just after it: real
  // CI failure on skill.feature's "argumentation" field (legacy QuickForm,
  // public/main/skills/assign.php) — its actual label markup is
  // `<label><span class="form_required">*</span>\n    Argumentation\n
  // </label>`, i.e. NEWLINE-and-indentation whitespace before the "*" too,
  // and trailing whitespace after the field name, neither of which the
  // original `^\*?\s*...$` accounted for — confirmed live that regex matched
  // zero elements against this exact label, while adding a leading `\s*`
  // (before the star) and a trailing `\s*` (before `$`) matched it correctly.
  // This fallback tier is only reached when id/name both miss, which is rare
  // but not impossible under CI timing (see resolveField above) — when it IS
  // reached, it must actually match, not hang for the rest of the test.
  const byLabel = page.getByLabel(new RegExp(`^\\s*\\*?\\s*${escapeRegExp(field)}\\s*$`, "i"))

  // FAIL FAST when NOTHING matches, instead of handing back a locator that
  // silently absorbs the entire test budget.
  //
  // This is the single biggest time-sink in debugging this suite. When a field
  // identifier is wrong or the field has genuinely moved, all three tiers miss,
  // and the caller then performs an auto-waiting action (fill/selectOption/
  // clear) on a locator that will never resolve — burning the full 90s, or a
  // full FIFTEEN MINUTES for anything tagged @long-scenario, and reporting it
  // as an opaque timeout on the label regex rather than "this field does not
  // exist". Several multi-hour investigations in this suite were exactly that:
  // a stale identifier (legacy `forum_comment` vs the Vue dialog's
  // `forum-comment`, the English label "Learning path name" vs the real id
  // `lp-title`, the long-dead `gradebook_add_eval` link) presenting as a hang.
  //
  // A bounded 15s existence check (matching the config's own expect timeout)
  // preserves every legitimate case — a field rendered late by an async fetch
  // still resolves, which is precisely what the tier comments above describe —
  // while converting "wrong identifier" from a 15-minute mystery into an
  // immediate, self-explaining error naming all three things that were tried.
  //
  // Deliberately does NOT throw when the element exists but is merely hidden or
  // disabled: that is a real, different condition the callers' own actionability
  // waits should report in their own words.
  await byLabel
    .first()
    .waitFor({ state: "attached", timeout: 15_000 })
    .catch(() => {})
  if (0 === (await byLabel.count())) {
    throw new Error(
      `No form field found for "${field}". Tried, in order: #${field} (id), ` +
        `[name="${field}"], and a label matching /^\\s*\\*?\\s*${field}\\s*$/i. ` +
        "If the page has migrated to Vue, the real id is often hyphenated " +
        "(e.g. legacy forum_comment -> forum-comment) — dump the live DOM " +
        "rather than trusting the legacy name or a .po translation.",
    )
  }
  return byLabel
}

// A plain .fill() sets the DOM value and dispatches one `input` event, which
// is enough for a plain <input> (e.g. Login.vue's fields) but was proven NOT
// enough for actionInstall.feature's Step5.vue admin password field: it's
// PrimeVue's <Password> widget, which auto-generates its own suggested value
// on mount. Confirmed via network trace that the installer's own
// auto-generated password went through to the real submission every time,
// never "admin" — first with plain .fill(), and clear()+pressSequentially()
// (simulated real keystrokes, the standard fix for rich components that
// ignore a batch value assignment) did NOT fix it either, so whatever's
// going on here isn't (only) an event-dispatch problem.
//
// Rather than guess at a third fill strategy blind, this now verifies its
// own result immediately via inputValue() and throws with full context if
// it doesn't match — turning a silent mismatch into an immediate, precise
// failure right here, instead of a confusing symptom several steps later
// (in this case: a 401 on a completely different login attempt). This is
// worth keeping permanently regardless of this specific bug — the same
// silent-mismatch class of issue could hit any field on any future feature.
//
// Atomic .fill() recovery on mismatch, not an immediate throw: real CI
// failure on ticket.feature's "title" field (BaseInputText inside a fresh
// BaseDialog — id="ticket-setting-title", name="title", TicketSettingsView.
// vue) — pressSequentially() landed a truncated value ("Vue Ti" instead of
// "Vue Ticket Project"), i.e. a PREFIX survived and the rest was lost, the
// signature of something interrupting mid-keystroke (most likely a re-render
// of the input triggered by its own first keystrokes' reactive side effects,
// e.g. an :is-invalid recompute) rather than a simple slow-render race.
// First tried a same-strategy retry (clear + pressSequentially again on
// mismatch) — that made things WORSE on the next CI run: it turned this
// truncation into 3 separate TinyMCE-never-initializes hangs plus a
// cascading 4th failure, i.e. repeating the exact per-keystroke interaction
// re-triggers whatever disruption caused the truncation in the first place.
// A single atomic .fill() as the recovery path sidesteps that entirely —
// one DOM value assignment + one input event, nothing for a mid-typing
// re-render to interrupt — while still preserving the original detection
// design for a field that's genuinely broken both ways (e.g. the PrimeVue
// <Password> widget below, which was already confirmed to defeat both
// pressSequentially AND a plain .fill() — this recovery attempt will fail
// exactly the same way for that case, and the throw below still fires).
async function fillReliably(locator: ReturnType<Page["locator"]>, value: string) {
  await locator.clear()
  await locator.pressSequentially(value)
  let actual = await locator.inputValue()
  if (actual !== value) {
    await locator.fill(value)
    actual = await locator.inputValue()
  }
  if (actual !== value) {
    throw new Error(
      `Fill did not take effect: expected "${value}", but the field's value is "${actual}" ` +
        `immediately after filling. This field likely isn't a plain <input> — see the ` +
        `comment above fillReliably() for the known case (PrimeVue's <Password> widget).`,
    )
  }
}

When("I fill in {string} for {string}", async ({ page }, value: string, field: string) => {
  await fillReliably(await resolveField(page, field), value)
})

// Mink actually registers TWO separate step regexes for a single-field fill —
// "I fill in X with Y" (field, value) and "I fill in Y for X" (value, field),
// same underlying fillField() action, just opposite argument order. Only the
// "for" form had been ported so far; course.feature is the first to use the
// "with" form ("I fill in 'title' with 'TEMP'").
When("I fill in {string} with {string}", async ({ page }, field: string, value: string) => {
  await fillReliably(await resolveField(page, field), value)
})

// Not ported — new, for specialCase2TeacherTools.feature's survey_code
// field (survey creation form). A hardcoded literal
// collides across repeated runs: the survey duplicate-code check
// (code+lang) queries with no course scoping at all (confirmed live — a
// survey created in one throwaway course blocked the identical code in a
// LATER, unrelated throwaway course with a generic "This survey code soon
// exists in this language" flash, silently returning id 0 rather than
// erroring loudly), so a fixed string isn't safe to reuse across test runs
// the way it would be for a course-scoped field.
When("I fill in {string} with a unique value prefixed {string}", async ({ page }, field: string, prefix: string) => {
  await fillReliably(await resolveField(page, field), `${prefix}${Date.now() % 1_000_000}`)
})

// Not ported — new, for databaseBeta.feature's learner. The e-mail address of an account is unique, and the
// soft-deleted accounts keep theirs reserved, so a fixed address collides on a second run against the same database.
// Not ported — new, for installDatabaseBeta.feature. Step 4 of the web installer offers only the database systems whose
// PHP extension is loaded, in a PrimeVue select; choosing one that is not offered fails here, which is the point.
When("I choose the database system {string}", async ({ page }, system: string) => {
  await page.locator("#dbDriverForm_alt").click()
  await page.locator("[role=option]", { hasText: system }).first().click()
})

When("I fill in {string} with a unique email prefixed {string}", async ({ page }, field: string, prefix: string) => {
  await fillReliably(await resolveField(page, field), `${prefix}${Date.now() % 1_000_000}@example.com`)
})

// Not ported — new. Submits a search/filter field by pressing Enter IN the
// field, rather than hunting for a separate submit button.
//
// Added for toolUsers.feature's course-user Subscribe view, where
// `I press "Search"` demonstrably fails to apply the filter: the failure
// snapshot shows the list still unfiltered (page 1 of ~60 available users,
// all Baggins/Boffin/Bolger) so the target user's row is simply not present,
// and the following assertion fails with a confusing "element(s) not found"
// about a name that does exist in the database. Verified live that pressing
// Enter in that same field DOES filter, reducing the table to the single
// expected row — the form's native submit path is reliable where locating the
// button was not.
//
// Worth knowing why the button is hard to hit there: its accessible name does
// not match `getByRole("button", { name: "Search", exact: true })` at all
// (confirmed live: 0 matches, the PrimeVue icon+label composition quirk
// already documented in pressButton), so pressButton falls through several
// tiers before reaching a text-content match — and this view additionally
// re-renders its list asynchronously around that moment. Pressing Enter
// sidesteps the whole question of which element is the submit control.
//
// Deliberately a separate step rather than a change to pressButton: plenty of
// other pages have a real, reliably-clickable "Search" button and there is no
// reason to route those through the keyboard.
When("I submit the field {string}", async ({ page }, field: string) => {
  const target = (await resolveField(page, field)).first()
  await target.click()
  await target.press("Enter")
})

// Mink's "I fill in the following:" (MinkContext::fillFields(), via Behat's
// TableNode::getRowsHash()) treats EVERY row as a field/value pair — there is
// no header row in this table shape. playwright-bdd's DataTable mirrors
// Cucumber's JS convention instead, where `.rows()` assumes row 0 IS a header
// and strips it (correct for `.hashes()`-style tables, wrong here) while
// `.raw()` returns every row verbatim. Using `.rows()` here silently dropped
// the FIRST field/value pair of every such table — e.g. career.feature's
// single-row table (career_title) fills nothing at all, and
// actionInstall.feature's Step 5 table silently never filled "passForm"
// (found in this session while porting career.feature, whose 1-row table
// made the bug immediately obvious: 0 rows survived `.rows()`, so nothing was
// ever filled). This retroactively explains the earlier, never-fully-closed
// "actionInstall.feature admin password" investigation (see gotcha 10 in
// memory) — the working theory then was a second, timing-related reset
// mechanism on top of the real Step5.vue hidden-input bug, but the simplest
// explanation is this: passForm was the first row in that table and was
// never actually filled by this step at all, so of course the installer's
// own auto-generated suggestion always went through. The CI escape hatch
// (CHAMILO_INSTALLER_DEFAULT_ADMIN_PASSWORD) and the Step5.vue fix are both
// still correct/worth keeping independently, but this was likely the actual
// proximate cause all along.
//
// The settle pass (re-check every field after the initial fill, re-fill any
// that drifted) is kept regardless — still a reasonable defense against a
// later row's fill resetting an earlier one, whatever the mechanism.
Then("I fill in the following:", async ({ page }, dataTable: DataTable) => {
  const rows = dataTable.raw()

  for (const [field, value] of rows) {
    await fillReliably(await resolveField(page, field), value)
  }

  for (const [field, value] of rows) {
    const locator = await resolveField(page, field)
    if ((await locator.inputValue()) !== value) {
      await fillReliably(locator, value)
    }
  }
})

// Mink's built-in attachFileToField (MinkContext, not custom FeatureContext
// code) — resolves relative paths against `files_path` (repo root, see
// `repoRoot` above); path.join here mirrors that same concatenation, and
// correctly collapses a leading "/" in `filePath` since it's not the first
// segment (unlike path.resolve, which would treat a leading-"/" second arg as
// re-rooting and drop repoRoot entirely).
When("I attach the file {string} to {string}", async ({ page }, filePath: string, field: string) => {
  await (await resolveField(page, field)).setInputFiles(path.join(repoRoot, filePath))
})

// Not ported — new, for toolDocument.feature's Uppy-based upload dialog
// (DocumentsUpload.vue). Uppy's <Dashboard> renders a real, visually-hidden
// <input type="file"> with no id/name/label resolveField() could match, so
// this bypasses that cascade entirely and targets the raw CSS selector
// directly — confirmed via a real run that setInputFiles() works on it
// despite the element being hidden (Playwright's own file-chooser action
// doesn't require visibility the way a click/fill does).
When("I attach the file {string} to the upload dropzone", async ({ page }, filePath: string) => {
  // Uppy's <Dashboard> renders more than one <input type="file"> (confirmed
  // via a real run: 2 matches, "strict mode violation") — .first() is the
  // one actually wired to the visible dropzone.
  await page.locator('input[type="file"]').first().setInputFiles(path.join(repoRoot, filePath))
})

// How long to wait for a TinyMCE instance to finish mounting. 20s matches the
// TINYMCE_READY_TIMEOUT already used by the ticket-settings step below, which
// was tuned against real CI.
//
// The bound matters far more than its exact value. `page.waitForFunction()` with
// NO timeout inherits the whole test timeout — which for an @long-scenario is
// FIFTEEN MINUTES. Real CI failure (2026-08-25): specialCase1Sessions' "Create
// courses, multilingual documents, exercises, forum, learning path and
// assessment activity" burned its entire 900s budget inside one such wait and
// then reported only `page.waitForFunction: Test timeout of 900000ms exceeded`
// — no editor id, no step name, and a page snapshot showing the dashboard
// rather than any editor, i.e. fifteen minutes spent to learn nothing.
//
// Same lesson as resolveField()'s fail-fast rewrite: an unbounded wait does not
// buy reliability, it converts a precise failure into an expensive mystery.
const TINYMCE_MOUNT_TIMEOUT = 20_000

// Wait for a specific TinyMCE editor, failing FAST and by name. `whatFor`
// should say which step is waiting, since the editor id alone is rarely enough
// to locate the culprit in a long scenario. tinymce.get() returns the editor
// before it initialises, and init reloads its content (tinymce-vue from the
// v-model, legacy pages from the textarea), so wait for `initialized`.
async function waitForTinymceEditor(page: Page, editorId: string, whatFor: string): Promise<void> {
  try {
    await page.waitForFunction((id) => Boolean((window as any).tinymce?.get(id)?.initialized), editorId, {
      timeout: TINYMCE_MOUNT_TIMEOUT,
    })
  } catch {
    throw new Error(
      `TinyMCE editor "#${editorId}" never mounted within ${TINYMCE_MOUNT_TIMEOUT}ms (${whatFor}). ` +
        `The element exists but tinymce.get("${editorId}") never finished initialising — usually the page ` +
        `navigated away/redirected before the editor initialised, or the legacy_app bundle that ` +
        `boots TinyMCE never loaded on this page. Current URL: ${page.url()}`,
    )
  }
}

// Ported from FeatureContext::iFillInWysiwygOnFieldWith(). The legacy admin
// pages (e.g. careers.php) use a TinyMCE editor bound to a hidden <textarea>,
// not a plain field — window.setContentFromEditor(id, content) (assets/js/
// legacy/app.js) is the same helper the original Behat step's JS shelled out
// to inline; only legacy pages load it (bundled in the legacy_app webpack
// entry), never the Vue SPA. Behat blindly slept 2000ms first "just in case
// ckeditor is loaded" (its own comment — the app actually uses TinyMCE, not
// CKEditor); waitForFunction polls for the real readiness signal instead.
Then("I fill in editor field {string} with {string}", async ({ page }, field: string, value: string) => {
  const fieldId = await (await resolveField(page, field)).getAttribute("id")
  if (!fieldId) {
    throw new Error(`Could not find an id for field with locator: ${field}`)
  }
  await waitForTinymceEditor(page, fieldId, `filling editor field "${field}"`)
  await page.evaluate(({ id, value }) => (window as any).setContentFromEditor(id, value), { id: fieldId, value })
})

// Ported from FeatureContext::iFillInTinyMceOnFieldWith() — distinct from
// "I fill in editor field ... with ..." above, which relies on
// window.setContentFromEditor(), a legacy-pages-only helper (assets/js/legacy/
// app.js, bundled only in the legacy_app webpack entry). ticket.feature's forms
// are Vue (TicketCreateView.vue/TicketSettingsView.vue), whose BaseTinyEditor
// wraps @tinymce/tinymce-vue with no custom `model-events` prop, so it falls
// back to that library's default modelEvents list, 'change input undo redo'
// (node_modules/@tinymce/tinymce-vue/lib/es2015/main/ts/Utils.js) to know when
// to emit update:modelValue. TinyMCE's own setContent() only fires internal
// SetContent/BeforeSetContent events, neither of which is in that list — so a
// bare setContent() would silently never reach the Vue v-model, and
// TicketCreateView.vue's submit blocks entirely on empty content
// (hasMessageContent check, content is a required field there). Firing
// 'change' explicitly after setContent() is what actually satisfies
// bindModelHandlers()'s listener.

// Not ported — new. Exercises the Etherpad-specific Wiki UI without making
// the browser suite depend on an external Etherpad service or on a mutable
// platform setting. The real /api/wiki/form response is kept intact except
// for forcing the editor branch on and disabling the legacy 20-minute lock;
// the session and snapshot calls are replaced with a same-origin in-page
// transport. The final Wiki save still goes to the real Chamilo endpoint, so
// this covers the Vue session -> iframe -> snapshot -> version-save flow while
// EtherpadClient itself remains covered by its PHP unit tests and separate
// integration checks.
const mockedEtherpadWikiContent = new WeakMap<Page, string>()

Given("the Etherpad Wiki editor transport is mocked", async ({ page }) => {
  mockedEtherpadWikiContent.set(page, "")

  await page.route("**/api/wiki/form**", async (route) => {
    const response = await route.fetch()
    const payload = (await response.json()) as {
      settings?: Record<string, unknown>
      requiresLock?: boolean
      lockAcquired?: boolean
    }

    payload.settings = {
      ...(payload.settings ?? {}),
      etherpadEnabled: true,
    }
    payload.requiresLock = false
    payload.lockAcquired = false

    await route.fulfill({ response, json: payload })
  })

  await page.route("**/api/wiki/page/*/etherpad/session**", async (route) => {
    const origin = new URL(route.request().url()).origin
    await route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({
        editorUrl: `${origin}/__playwright__/etherpad`,
        expiresAt: Math.floor(Date.now() / 1000) + 3600,
      }),
    })
  })

  await page.route("**/api/wiki/page/*/etherpad/snapshot**", async (route) => {
    await route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({ content: mockedEtherpadWikiContent.get(page) ?? "" }),
    })
  })

  await page.route("**/__playwright__/etherpad", async (route) => {
    await route.fulfill({
      status: 200,
      contentType: "text/html; charset=utf-8",
      body: `<!doctype html>
<html lang="en">
  <body>
    <label for="etherpad-editor">Etherpad editor</label>
    <textarea id="etherpad-editor" aria-label="Etherpad editor"></textarea>
  </body>
</html>`,
    })
  })
})

When("I fill in the collaborative Wiki editor with {string}", async ({ page }, value: string) => {
  const editor = page.frameLocator('iframe[title="Collaborative Wiki editor"]').locator("#etherpad-editor")

  await expect(editor).toBeVisible()
  await editor.fill(value)
  mockedEtherpadWikiContent.set(page, `<p>${value}</p>`)
})

Then("I fill in tinymce field {string} with {string}", async ({ page }, field: string, value: string) => {
  const fieldId = await (await resolveField(page, field)).getAttribute("id")
  if (!fieldId) {
    throw new Error(`Could not find an id for field with locator: ${field}`)
  }
  await waitForTinymceEditor(page, fieldId, `filling tinymce field "${field}"`)
  await page.evaluate(
    ({ id, value }) => {
      const editor = (window as any).tinymce.get(id)
      editor.setContent(value)
      editor.fire("change")
      editor.fire("input")
      editor.save()
    },
    { id: fieldId, value },
  )
})

// Not ported — new, replaces the separate "click add" + "fill title" +
// "fill tinymce" step sequence for ticket.feature's 4 "Create a Ticket X"
// scenarios (project/category/status/priority) with one atomic, retriable
// unit. Real, confirmed CI-only flake, never once reproduced across repeated
// local runs on a stable, uncontended box: TinyMCE's own init() for the
// dialog's description editor occasionally never completes — no console
// error, no exception, completely silent — and the target element itself
// stops existing in the DOM shortly after (confirmed live via a direct
// diagnostic script). A real CI trace showed the page load and the
// dialog-open click alone had already taken ~10s combined before the dialog
// even opened on the run that hit this, pointing to a resource-contention-
// sensitive race inside TinyMCE's own third-party init code — more likely
// to surface on a loaded shared CI runner than a dedicated local box — not
// a bug in our own step code or the Vue component. Once it happens, waiting
// longer never recovers it (the element is just gone); the only real fix is
// a fresh mount, i.e. closing and reopening the dialog. A prior, narrower
// retry attempt elsewhere (just re-typing a truncated title on mismatch)
// made a DIFFERENT failure worse, so this retries the WHOLE open+fill
// sequence as one unit rather than repeating just the doomed action in place.
//
// A single retry (2 attempts total) still surfaced this in real CI runs —
// each fresh mount is an independent roll of the same race, not a guaranteed
// recovery, so one retry only halves the odds of hitting the ceiling rather
// than closing it. Bumped to 2 retries (3 attempts total), which is as far
// as this can go without risking the outer 90s test timeout (playwright.
// config.ts): 3 attempts at the existing 10s/20s sub-timeouts fit with room
// to spare for the rest of the scenario's own steps, but raising either
// sub-timeout too would eat back into that margin, so both are left as-is —
// the extra attempt is the lever that actually helps here (a fresh mount
// each time), not more patience on a mount that's already stuck.
When(
  "I create a ticket setting with title {string} and description {string}",
  async ({ page }, title: string, description: string) => {
    const STEP_TIMEOUT = 10_000
    const TINYMCE_READY_TIMEOUT = 20_000
    const CANCEL_TIMEOUT = 5_000
    const MAX_ATTEMPTS = 3

    async function openAndFill(): Promise<boolean> {
      await page.locator("#ticket-settings-add:visible").first().click({ timeout: STEP_TIMEOUT })
      await fillReliably(await resolveField(page, "title"), title)

      // Known id from TicketSettingsView.vue's `editor-id="ticket-setting-description"`,
      // set on BaseTinyEditor's own element as soon as it mounts, well before
      // tinymce.init() itself completes — located directly with a bounded wait
      // rather than through resolveField()'s generic id/name/label tiers.
      // BaseTinyEditor renders no <label> at all, so resolveField's getByLabel
      // fallback can never match and would wait UNBOUNDED (no timeout of its
      // own) for a match that can never come. Real CI failure: this exact path
      // burned the entire 90s test timeout before ever reaching the tinymce
      // wait below, leaving no time for the close-and-retry recovery.
      const fieldId = "ticket-setting-description"
      await page.locator(`#${fieldId}`).waitFor({ state: "attached", timeout: STEP_TIMEOUT })

      try {
        await page.waitForFunction((id) => Boolean((window as any).tinymce?.get(id)?.initialized), fieldId, {
          timeout: TINYMCE_READY_TIMEOUT,
        })
      } catch {
        return false
      }
      await page.evaluate(
        ({ id, value }) => {
          const editor = (window as any).tinymce.get(id)
          editor.setContent(value)
          editor.fire("change")
        },
        { id: fieldId, value: description },
      )
      return true
    }

    async function tryOpenAndFill(): Promise<boolean> {
      try {
        return await openAndFill()
      } catch {
        return false
      }
    }

    for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
      if (await tryOpenAndFill()) return

      if (attempt === MAX_ATTEMPTS) {
        throw new Error(
          `TinyMCE editor "ticket-setting-description" never became ready, even after closing and reopening the dialog ${MAX_ATTEMPTS - 1} times.`,
        )
      }

      // Recovery: discard the stuck dialog (and its never-initialized editor)
      // and reopen it fresh. Bounded AND tolerant of the click itself
      // failing: a real CI trace showed the whole dialog — not just the
      // editor — can already be gone by this point, so there may be no
      // Cancel button left to click at all. Either way, only a fresh mount
      // for the retry matters; a prior version of this recovery clicked
      // Cancel with no timeout, which then hung for the rest of the 90s test
      // timeout in 4 of 5 observed CI failures once the button was never
      // going to appear.
      await page
        .getByRole("button", { name: "Cancel", exact: true })
        .click({ timeout: CANCEL_TIMEOUT })
        .catch(() => {})
    }
  },
)

// The forum page has two buttons with the same "Add forum" accessible name.
// Select one explicitly; otherwise Playwright's strict-mode error is swallowed
// by the retry and incorrectly reported as a TinyMCE initialization failure.
// Keep a fresh-dialog retry for an actual editor initialization timeout.
When(
  "I open the forum dialog with {string} and fill title {string} and description {string}",
  async ({ page }, openLabel: string, title: string, description: string) => {
    const STEP_TIMEOUT = 10_000
    const TINYMCE_READY_TIMEOUT = 20_000
    const MAX_ATTEMPTS = 3
    const editorId = "forum-comment"

    async function openAndFill(): Promise<boolean> {
      await page.getByRole("button", { name: openLabel, exact: true }).first().click({ timeout: STEP_TIMEOUT })
      await fillReliably(page.locator("#forum-title"), title)
      await page.locator(`#${editorId}`).waitFor({ state: "attached", timeout: STEP_TIMEOUT })
      try {
        await page.waitForFunction((id) => Boolean((window as any).tinymce?.get(id)?.initialized), editorId, {
          timeout: TINYMCE_READY_TIMEOUT,
        })
      } catch {
        return false
      }
      await page.evaluate(
        ({ id, value }) => {
          const editor = (window as any).tinymce.get(id)
          editor.setContent(value)
          editor.fire("change")
          editor.fire("input")
          editor.save()
        },
        { id: editorId, value: description },
      )
      return true
    }

    for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
      if (await openAndFill().catch(() => false)) return
      if (attempt === MAX_ATTEMPTS) {
        throw new Error(`TinyMCE editor "${editorId}" never became ready after ${MAX_ATTEMPTS} dialog openings.`)
      }
      await page.keyboard.press("Escape")
      await page.waitForTimeout(500)
    }
  },
)

// Not ported — new, for toolGlossary.feature's "Create glossary term"
// scenario. Real, confirmed live flake on the shared box (reproduced
// directly via a raw script, not just from a single test failure):
// GlossaryForm.vue's submitGlossaryForm() sometimes shows the "Could not
// create glossary term" error toast and stays on the create form EVEN
// THOUGH the POST to /api/glossaries already returned 201 and the row was
// actually persisted — confirmed by querying /api/glossaries?q=<title>
// immediately after such a "failure" and finding the row already there.
// Repeating the same title on a naive retry would then collide with that
// already-created row (CGlossary enforces a "glossary term already exists"
// uniqueness check) and fail a SECOND time for a different reason, making
// a blind retry actively worse. Instead: after Save, if the error toast
// shows up, check whether the term was actually created despite it (GET
// the collection filtered by title) before deciding whether to retry —
// only a genuine failure (term truly absent) retries the form submit once.
When(
  "I create the glossary term {string} with description {string}",
  async ({ page }, title: string, description: string) => {
    async function submit() {
      await page.locator("#term-name").fill(title)
      await page.locator("#term-description").fill(description)
      await page.locator("button", { hasText: "Save term" }).first().click()
      // Race the two possible outcomes rather than waiting for either one's
      // own fixed timeout first — whichever happens first tells us which
      // path to take next.
      await Promise.race([
        page.waitForURL((url) => !url.pathname.includes("/create"), { timeout: 10_000 }).catch(() => {}),
        page
          .getByText("Could not create glossary term")
          .waitFor({ timeout: 10_000 })
          .catch(() => {}),
      ])
    }

    async function termExists(): Promise<boolean> {
      const cid = new URLSearchParams(new URL(page.url()).search).get("cid") ?? ""
      const gid = new URLSearchParams(new URL(page.url()).search).get("gid") ?? ""
      const response = await page.request.get(
        `/api/glossaries?cid=${encodeURIComponent(cid)}&gid=${encodeURIComponent(gid)}&q=${encodeURIComponent(title)}`,
        { headers: { Accept: "application/ld+json" } },
      )
      const rows = await response.json().catch(() => [])
      return Array.isArray(rows) && rows.some((row) => row.title === title)
    }

    await submit()
    if (await termExists()) {
      // Created for real, whether or not the error toast fired — the SPA
      // may still be sitting on the create form if it did; navigate to the
      // list so the caller's own "I should see" assertion has something to
      // find.
      if (page.url().includes("/create")) {
        await page.goBack()
        await page.waitForLoadState("domcontentloaded")
      }
      return
    }
    // Genuinely not created — retry the whole submit exactly once.
    await submit()
    if (!(await termExists())) {
      throw new Error(`Glossary term "${title}" was not created after two attempts.`)
    }
    if (page.url().includes("/create")) {
      await page.goBack()
      await page.waitForLoadState("domcontentloaded")
    }
  },
)

// Not ported — new, for toolWork.feature's Vue create/edit assignment
// dialogs (AssignmentForm.vue-style). BaseTinyEditor generates a fresh,
// unpredictable instance id per mount (`tiny-vue_<random>`) rather than a
// stable one tied to the field name, so there's no id to resolveField()
// against at all — confirmed via a real DOM dump. Since these dialogs only
// ever have ONE editor open at a time, `tinymce.activeEditor` reliably
// identifies it without needing an id.
Then("I fill in the active tinymce editor with {string}", async ({ page }, value: string) => {
  // Bounded for the same reason as waitForTinymceEditor() — see its comment.
  // Unbounded, this inherits the test timeout (15 minutes on an @long-scenario).
  // Wait for `initialized`, not just activeEditor: TinyMCE sets activeEditor before its
  // plugins load, and tinymce-vue resets the content to the v-model on `init`.
  try {
    await page.waitForFunction(() => Boolean((window as any).tinymce?.activeEditor?.initialized), undefined, {
      timeout: TINYMCE_MOUNT_TIMEOUT,
    })
  } catch {
    throw new Error(
      `No active TinyMCE editor appeared within ${TINYMCE_MOUNT_TIMEOUT}ms. ` +
        `tinymce.activeEditor stayed undefined, so the dialog holding the editor probably never ` +
        `opened (or closed again before this step ran). Current URL: ${page.url()}`,
    )
  }
  await page.evaluate((value) => {
    const editor = (window as any).tinymce.activeEditor
    editor.setContent(value)
    editor.fire("change")
    editor.fire("input")
    editor.save()
  }, value)
})

// Reads back what a page pre-filled in its only open editor (e.g. the exercise correction
// page's notification message), as text so the assertion does not depend on the markup.
Then("the active tinymce editor should contain {string}", async ({ page }, value: string) => {
  await expect
    .poll(
      () =>
        page.evaluate(() => {
          const editor = (window as any).tinymce?.activeEditor

          return editor ? String(editor.getContent({ format: "text" })) : ""
        }),
      { timeout: TINYMCE_MOUNT_TIMEOUT },
    )
    .toContain(value)
})

// Mink's "I check ..." checks a checkbox, same id -> name -> label resolution.
Then("I check {string}", async ({ page }, field: string) => {
  await (await resolveField(page, field)).check()
})

// Not ported — new, symmetric counterpart for toolAssessments.feature's
// teardown (unchecking "Generate certificates" again after the scenario
// that turned it on). Mink has no built-in "I uncheck" step; same
// resolution cascade as "I check" above.
Then("I uncheck {string}", async ({ page }, field: string) => {
  await (await resolveField(page, field)).uncheck()
})

// Not ported — new, for toolUsers.feature's table selection checkboxes. Those
// are BaseCheckbox (PrimeVue) instances: the real <input> is transparent and
// sits on top of the styled box, so it still resolves and clicks like any
// checkbox, but its state has to be asserted explicitly — a "should see" on
// the surrounding text cannot tell a select-all header apart from one row.
Then(/^the checkbox "([^"]*)" should( not)? be checked$/, async ({ page }, field: string, negated?: string) => {
  const locator = (await resolveField(page, field)).first()

  if (negated) {
    await expect(locator).not.toBeChecked()
    return
  }

  await expect(locator).toBeChecked()
})

// Same components, for the "some rows selected" state of a select-all header.
// It lives ONLY in the input's `indeterminate` DOM property — no attribute, no
// class, nothing a selector can reach — and PrimeVue writes it from its own
// updated() hook, one tick after the model changes, hence the polling.
Then(/^the checkbox "([^"]*)" should( not)? be indeterminate$/, async ({ page }, field: string, negated?: string) => {
  const locator = (await resolveField(page, field)).first()

  // !negated, not `undefined === negated`: playwright-bdd hands an unmatched
  // optional group over as null, so the strict check inverted the assertion.
  await expect.poll(() => locator.evaluate((el: HTMLInputElement) => el.indeterminate)).toBe(!negated)
})

// Not ported — new, for toolAssessments.feature's "Create an evaluation"
// scenario. gradebook_add_result.php's per-learner score field is
// genuinely id/name "score[<numeric user id>]" (confirmed live) — the
// Behat original hardcoded "score[5]", assuming a fixed seed order that
// doesn't hold on this box (acostea is id 57 here). Same
// look-up-by-username-instead-of-hardcoding pattern already established
// for "I have a friend named ..." above, via the same /api/users endpoint
// used elsewhere in this file.
When("I fill in the score for {string} with {string}", async ({ page }, username: string, value: string) => {
  const response = await page.request.get(`/api/users?username=${encodeURIComponent(username)}`, {
    headers: { Accept: "application/ld+json" },
  })
  const { "hydra:member": members } = await response.json()
  const userId = members?.[0]?.id
  if (!userId) {
    throw new Error(`Could not resolve a user id for username "${username}"`)
  }
  // Legacy gradebook_add_result.php used name="score[<id>]". The Vue
  // GradebookEvaluationResultsView uses id="gradebook-score-<id>" (a
  // PrimeVue InputNumber; name is not forwarded onto the inner <input>).
  const locator = page.locator(`[name="score[${userId}]"], #gradebook-score-${userId}`).first()
  await locator.waitFor({ state: "visible" })
  await fillReliably(locator, value)
})

// Ported from FeatureContext::iCheckTheRadioButton(): resolves a radio input
// by its associated <label> text (Mink's findField() also allows id/name,
// but course.feature's own usage — "Private access (access authorized to
// group members only)" — is plainly label text, not an id/name value) and
// checks it. getByLabel handles both a wrapping <label> and a <label for="">
// pointing at the input, matching findField()'s own resolution.
//
// {exact: true} is required: createUser.feature's "No" (the "Send mail to
// new user" radio, on the Vue user_add.php replacement) is a case-insensitive
// SUBSTRING of an unrelated extra field's aria-label, "Event notifications"
// ("**no**tifications") — confirmed live, a real CI failure. Same class of
// false-positive-substring-match trap as course.feature's "TEMP"/"template"
// gotcha; a radio button's own label is always a short, exact phrase like
// "Yes"/"No", never one meant to substring-match something else.
When("I check the {string} radio button", async ({ page }, label: string) => {
  await page.getByLabel(label, { exact: true }).check()
})

type ExerciseAnswerHistoryResponse = {
  exerciseId: number
  attemptId: number
  questionId: number
  logOnly: boolean
}

const exerciseAnswerHistoryMonitors = new WeakMap<
  Page,
  { responses: ExerciseAnswerHistoryResponse[]; listener: (response: Response) => void }
>()

// ExercisePlayerView records a live choice change separately from the draft
// save triggered by "Next question". Observe real successful API responses;
// do not submit synthetic answers or alter the exercise's final score.
When("I start monitoring exercise answer history", async ({ page }) => {
  const previous = exerciseAnswerHistoryMonitors.get(page)
  if (previous) {
    page.off("response", previous.listener)
  }

  const responses: ExerciseAnswerHistoryResponse[] = []
  const listener = (response: Response) => {
    const request = response.request()
    if (request.method() !== "POST" || !response.ok()) {
      return
    }

    const match = new URL(response.url()).pathname.match(/^\/api\/exercise\/runtime\/(\d+)\/attempt\/(\d+)\/answer$/)
    if (!match) {
      return
    }

    try {
      const body = request.postDataJSON()
      const questionId = Number(body?.questionId)
      if (!Number.isInteger(questionId) || questionId <= 0 || body?.reviewLaterOnly === true) {
        return
      }

      responses.push({
        exerciseId: Number(match[1]),
        attemptId: Number(match[2]),
        questionId,
        logOnly: body?.logOnly === true,
      })
    } catch {
      // Ignore unrelated requests that do not contain a JSON answer body.
    }
  }

  page.on("response", listener)
  exerciseAnswerHistoryMonitors.set(page, { responses, listener })
})

Then("the exercise should record a live change and a draft save for the same question", async ({ page }) => {
  const monitor = exerciseAnswerHistoryMonitors.get(page)
  if (!monitor) {
    throw new Error("Exercise answer history monitoring has not been started")
  }

  try {
    await expect
      .poll(
        () => {
          const changed = monitor.responses.find((entry) => entry.logOnly)
          const draftSaved = changed
            ? monitor.responses.some(
                (entry) =>
                  !entry.logOnly &&
                  entry.exerciseId === changed.exerciseId &&
                  entry.attemptId === changed.attemptId &&
                  entry.questionId === changed.questionId,
              )
            : false

          return { liveChange: Boolean(changed), draftSaved }
        },
        { timeout: 20_000 },
      )
      .toEqual({ liveChange: true, draftSaved: true })
  } finally {
    page.off("response", monitor.listener)
    exerciseAnswerHistoryMonitors.delete(page)
  }
})

// Ported from FeatureContext::iCheckTheRadioButtonBasedInSelector(). Unlike
// the label-based step above, this one takes a raw CSS selector directly
// (createUser.feature's "#send_mail_no") — the original PHP step just set the
// DOM `checked` property via jQuery with no real user interaction/events;
// .check() is the direct Playwright equivalent (a real click, which also
// covers any onclick/change listener the original's bare .prop() skipped).
When("I check the {string} radio button selector", async ({ page }, selector: string) => {
  await page.locator(selector).check()
})

// Ported from FeatureContext::iCheckTheRadioButtonWithValue(). The original
// shelled out to jQuery to force the DOM `checked` property directly
// (`$('input[type="radio"][name=X][value=Y]').prop('checked', true)`) — a
// real .check() click is the direct Playwright equivalent and also fires any
// onclick/change listener the original bypassed. Used for platform settings
// rendered as name/value radio groups (e.g. toolLp.feature's
// "hide_scorm_pdf_link" YesNoType setting), where the two options share one
// `name` and are distinguished only by `value`, not by a stable id.
Given("I check the {string} radio button with {string} value", async ({ page }, name: string, value: string) => {
  await page.locator(`input[type="radio"][name="${name}"][value="${value}"]`).check()
})

// Not ported — new, for toolLp.feature's PDF-export-icon platform-setting
// check (an icon whose only identifier is its `title` attribute, shown/
// hidden entirely based on a setting — no surrounding text to assert on).
Then("I should see an icon with title {string}", async ({ page }, title: string) => {
  await expect(page.locator(`[title="${title}"]`).first()).toBeVisible()
})

Then("I should not see an icon with title {string}", async ({ page }, title: string) => {
  await expect(page.locator(`[title="${title}"]`)).toHaveCount(0)
})

// Not ported — new. Mirrors FeatureContext's own generic Select2/ajax-select
// steps (iFillInSelectInputWithAndSelect / iFillInAjaxSelectInputWithAndSelect)
// but drives the REAL widget through the UI instead of shelling out to jQuery,
// for any FormValidator::addSelectAjax() field (Select2 + a real AJAX search
// endpoint — course_add.php's course_categories, session_add.php's
// coach_username/courses/users — not a plain <select>, so resolveField()/
// selectOption() don't apply). Typing into the search box triggers the AJAX
// call; getByRole('option') naturally waits out the "Searching…" placeholder
// (no result exists until the request resolves) instead of racing it.
//
// Tries an exact-ish named match first (safer when a search can return more
// than one loosely-matching result, e.g. course_add.php's category search),
// then falls back to whatever the server returned first: for some fields the
// searched text is not what's DISPLAYED — session_add.php's coach_username
// searches by username (e.g. "mmosquera") but Select2 there renders full
// names ("Michela Mosquera Guardamino"), so a name-based match would never
// find anything even though the correct (and only) result is right there.
// The server already did the actual matching (that's what the search query
// just triggered), so falling back to "first result" is safe once a named
// match is confirmed absent, not just slow to appear.
//
// Uses the raw `[role="option"]` ATTRIBUTE selector, not getByRole("option"):
// two failed attempts first. (1) Unscoped getByRole("option") matches ANY
// option-role element on the page, including a plain native <select>'s
// <option> children (implicit ARIA role, no literal attribute) — on
// session_add.php's "advanced settings" panel, which has three native
// <select>s (session template, category, status) visible at the same time
// as the coach_username Select2, this reliably grabbed the category select's
// static "none" option instead of the real search result. (2) Scoping to the
// field's own DOM parent (on the theory the results dropdown renders
// alongside the search box) also failed — Select2 renders its dropdown/
// listbox APPENDED TO document.body as a floating overlay, not nested inside
// the original field's container at all, so that scoped locator never found
// anything, even for the previously-working simple case. `[role="option"]`
// (an attribute selector) only matches elements with that EXACT literal HTML
// attribute — Select2's real dropdown items have it (confirmed via a real
// accessibility snapshot), native <option> elements never do (their role is
// computed/implicit, not a DOM attribute) — so this naturally excludes
// unrelated native selects without needing correct DOM scoping at all.
When("I select {string} from the ajax select {string}", async ({ page }, optionText: string, fieldId: string) => {
  const searchField = page.locator(`#${fieldId}`).locator("..").locator(".select2-search__field")
  await searchField.click()
  await searchField.fill(optionText)
  const named = page.locator('[role="option"]', { hasText: optionText })
  if (await isSoonVisible(named, 3000)) {
    await named.first().click()
    return
  }
  await page.locator('[role="option"]').first().click()
})

// Mink's "I select X from Y" (a <select>'s option, matched by its visible
// label) replaces the current selection entirely — correct for a plain
// single-select, and for a multi-select it's always the FIRST of a
// "select" + N "additionally select" sequence in these .feature files, so
// starting from a clean selection is exactly right.
Then("I select {string} from {string}", async ({ page }, optionLabel: string, field: string) => {
  await failIfLoginPage(page, `select "${optionLabel}" from "${field}"`)
  const locator = await resolveField(page, field)
  // Prefer the visible LABEL (the normal case) — but fall back to the
  // option's VALUE when no option's text equals the given string. Real CI
  // failure on testparkur.beeznest.com: a "Multiple selection drop-down"
  // extra field option stored as value "vie-quotidienne" renders with a
  // humanized visible label "Vie quotidienne" — a caller passing the value
  // (the semantic identifier used when the option was created) would
  // otherwise hang the full test budget waiting for a label match that can
  // never exist.
  const hasLabel = await locator
    .locator("option", { hasText: new RegExp(`^\\s*${escapeRegExp(optionLabel)}\\s*$`) })
    .count()
  if (hasLabel > 0) {
    await locator.selectOption({ label: optionLabel })
  } else {
    await locator.selectOption({ value: optionLabel })
  }
})

// Not ported — new, for translateHtmlFallback.feature's YesNoType toggle
// (form_translate_html). Unlike a language field's option labels (e.g.
// course_language's "Deutsch"/"Español" — a language's own native name,
// invariant regardless of UI locale), YesNoType's "Yes"/"No" choice labels
// (src/CoreBundle/Form/Type/YesNoType.php) are real translatable UI chrome:
// confirmed live on this shared box, currently rendering as "Sí"/"No" (its
// current admin/session locale is Spanish), which made the label-based step
// above hang forever looking for a literal "Yes" option that doesn't exist
// under that locale. The underlying <option value="true"|"false"> values are
// never translated, so selecting by value sidesteps the whole problem.
Then("I select the value {string} from {string}", async ({ page }, optionValue: string, field: string) => {
  await failIfLoginPage(page, `select value "${optionValue}" from "${field}"`)
  await (await resolveField(page, field)).selectOption({ value: optionValue })
})

// Mink's "I additionally select X from Y" adds one more option to a
// <select multiple> without clearing whatever's already selected.
// Playwright's selectOption() always sets the *entire* selection to
// whatever array it's given (there's no built-in "add one" variant), so
// this reads the currently-selected option labels first and re-selects
// the union of those plus the new one.
Then("I additionally select {string} from {string}", async ({ page }, optionLabel: string, field: string) => {
  const locator = await resolveField(page, field)
  const currentLabels: string[] = await locator.evaluate((el) =>
    Array.from((el as HTMLSelectElement).selectedOptions).map((option) => option.label),
  )
  await locator.selectOption([...currentLabels, optionLabel].map((label) => ({ label })))
})

// Not ported from Behat — the original adminSettings.feature (and every
// OTHER feature below found to mutate a platform setting) has no teardown
// at all and just leaves platform settings permanently changed for the rest
// of the run. Real, confirmed consequence: createUser.feature's "Create a
// HRM user" sets admins_can_set_users_pass to Yes and never reverts it;
// sessionManagement.feature's two "Check session description..." scenarios
// leave show_session_description at Yes (its schema default is No — this
// one was a genuine unrestored leak, not a coincidence); toolLp.feature's
// two "Check the PDF export..." scenarios happen to leave hide_scorm_pdf_
// link at Yes, its actual schema default, but only because that scenario
// runs last — pure luck of ordering, not a deliberate guarantee. All three
// were confirmed live on this project's own long-lived test instance,
// already stuck at Yes from earlier runs. And this is exactly the same
// class of bug that caused toolGroup.feature's "0 categories rendered"
// mystery (allow_group_categories toggled by adminSettings.feature,
// restored too late relative to other files running concurrently) —
// except these three were never even caught by an @settings-style restore
// in the first place.
//
// registerSettingsGuard() makes this pattern reusable instead of the one
// hardcoded copy adminSettings.feature used to have: each feature file that
// touches a platform setting gets its OWN tag and its OWN small pages list
// (not one shared global list every tagged file would otherwise redundantly
// snapshot/restore in full) — snapshot whatever each setting's actual
// current value already is (not a hardcoded assumed default, which could be
// wrong for a given instance and would itself be an unwanted mutation)
// before any scenario in that file mutates it, then restore exactly that
// once after the file's last scenario finishes.
//
// CORRECTION (2026-08-25) — the paragraph that used to sit here claimed these
// were "Playwright's own per-file hooks ... not a single global per-worker
// lifetime", and that each tag therefore got its own independent restore
// cycle. That is wrong for AfterAll, and believing it is what let the bug
// below ship. playwright-bdd's own source says so explicitly
// (node_modules/playwright-bdd/dist/runtime/bddWorkerFixtures.js):
//
//   "We can't detect when the last test for tagged AfterAll hook is executed
//    ... The solution: collect and run all AfterAll hooks in worker teardown
//    phase."
//
// So BeforeAll really is per-file, but EVERY tagged AfterAll in the worker is
// deferred and run together at the very end, inside one `$registerAfterAllHooks`
// fixture teardown governed by a SINGLE budget (the config `timeout`, 90s).
// Two consequences that drive the design below:
//
//  1. The budget is GLOBAL across all guards, not per guard. Under `workers: 1`
//     one worker runs every file, so all ~9 restores land in that one teardown.
//     Nine restores x (admin page load + Save + settle) does not fit in 90s.
//  2. The restores therefore happen AFTER every test has finished, so they
//     cannot protect any test in the same run — their only real job is leaving
//     a persistent box clean for the NEXT run (CI reinstalls the DB each time,
//     so this matters locally far more than in CI).
//
// Given (2), a restore that cannot finish must never fail the run: a cleanup
// failure is not a test failure. Blowing the budget made CI report the whole
// job red on a run where all 410 tests PASSED — a maximally confusing signal.
// Hence the shared deadline and the per-restore try/catch below: the teardown
// does as much as it can inside a budget it is guaranteed to fit in, and
// reports anything it had to skip instead of throwing.
//
// The deadline is module-level and lazily initialised on first use precisely
// because it must be shared by every guard, not restarted by each one.
const TEARDOWN_BUDGET_MS = 50_000
let teardownDeadline: number | null = null

function teardownBudgetExhausted(): boolean {
  if (null === teardownDeadline) {
    teardownDeadline = Date.now() + TEARDOWN_BUDGET_MS
  }
  return Date.now() > teardownDeadline
}

// 50s of restoring, inside a 90s fixture budget, deliberately leaves ~40s of
// slack: the check happens BEFORE each restore, so one already-in-flight
// restore (whose gotoReliably() can itself retry a slow admin page) still has
// room to finish without tripping the fixture timeout.
function warnSkippedRestore(field: string, reason: string): void {
  // Deliberately console.warn and not a throw — see the note above on why a
  // cleanup failure must not fail the run. This still surfaces in CI logs, so
  // a box that stops getting restored is visible rather than silent.
  console.warn(`[settings-guard] did NOT restore "${field}" (${reason}). It may be left mutated.`)
}

function registerSettingsGuard(tag: string, pages: { path: string; field: string }[]) {
  const snapshot = new Map<string, string[]>()

  // Shared between BeforeAll and AfterAll deliberately: creating a *fresh*
  // browser context in AfterAll (as a first attempt did) raced against
  // Playwright's own worker teardown — by the time AfterAll runs, the worker
  // has finished all its assigned tests and is winding down, and a brand new
  // context's navigation could never complete (a plain "Sign in" click hung
  // past even a very generous per-action timeout). Keeping the one context
  // BeforeAll already opened alive in between, instead of closing and
  // recreating it, sidesteps that race entirely — it's an already-running,
  // healthy context the whole time, just idle between the two hooks.
  let guardPage: import("@playwright/test").Page | undefined

  BeforeAll({ tags: tag }, async ({ browser, baseURL }) => {
    const page = await loginAsAdminOnFreshPage(browser, baseURL)
    guardPage = page
    for (const { path, field } of pages) {
      await gotoReliably(page, path)
      const values: string[] = await page
        .locator(`#${field}`)
        .evaluate((el) => Array.from((el as HTMLSelectElement).selectedOptions).map((option) => option.value))
      snapshot.set(field, values)
    }
  })

  AfterAll({ tags: tag }, async () => {
    if (!guardPage) return
    const page = guardPage
    for (const { path, field } of pages) {
      const values = snapshot.get(field)
      if (!values) continue
      if (teardownBudgetExhausted()) {
        warnSkippedRestore(field, "shared teardown budget exhausted")
        continue
      }
      try {
        // Deliberately NOT gotoReliably() here, even though every other
        // navigation in this file uses it. It retries up to 5 times, and with
        // no `navigationTimeout` configured each attempt gets page.goto's own
        // 30s default — so one call can occupy 150s. Inside a teardown whose
        // TOTAL budget is 90s that is not a retry policy, it is an overrun
        // waiting to happen, and it is why the 50s deadline above was not
        // enough on its own: the deadline is only consulted BETWEEN restores,
        // so a single call that runs long sails straight past it.
        //
        // A bounded single attempt is the right trade for cleanup: worst case
        // per restore drops from ~150s to ~15s, so nine restores fit inside the
        // deadline with room to spare, and a restore that genuinely cannot load
        // its page is exactly the one we want to skip-and-warn rather than
        // retry four more times.
        await page.goto(path, { timeout: 10_000, waitUntil: "domcontentloaded" })
        const select = page.locator(`#${field}`)
        if ("@settings-fontResize" === tag) {
          await select.evaluate(
            (element, restoredValues) => {
              if (!(element instanceof HTMLSelectElement)) {
                throw new Error("Expected a native settings select element.")
              }
              if (
                1 !== restoredValues.length ||
                !Array.from(element.options).some((option) => option.value === restoredValues[0])
              ) {
                throw new Error("The original accessibility setting is no longer available.")
              }
              element.value = restoredValues[0]
              element.dispatchEvent(new Event("input", { bubbles: true }))
              element.dispatchEvent(new Event("change", { bubbles: true }))
            },
            values,
            { timeout: 5_000 },
          )
        } else {
          await select.selectOption(
            values.map((value) => ({ value })),
            { timeout: 5_000 },
          )
        }
        // "Save settings" (not "Save"): matches the literal button text on
        // every /admin/settings/* page confirmed live (both the
        // search_settings?keyword=... pages and category pages like
        // /admin/settings/lp) — pressButton()'s early exact-match tiers need
        // the literal text, not a substring; "Save" alone only happens to
        // work via its much later substring-fallback tier.
        await pressButton(page, "Save settings")
        // "Save settings" is a form submit — likely POST-redirect-GET under
        // the hood. The NEXT iteration's own gotoReliably() absorbs a
        // still-lagging redirect from this Save if one occurs, so this wait
        // just needs to be reasonable, not airtight.
        //
        // 3s, not 10s, and that number is the whole fix rather than a tweak.
        // This app has persistent background polling (notifications, chat
        // presence), so networkidle frequently NEVER settles here and the wait
        // runs to its full bound every time. At 10s x 9 restores that is 90s
        // of pure waiting — the entire shared fixture budget, spent doing
        // nothing, which is precisely how a run with 410/410 passing tests
        // still reported a red CI job. Measured, not assumed: the failing CI
        // teardown died on the 6th of 9 restores.
        await page.waitForLoadState("networkidle", { timeout: 3_000 }).catch(() => {})
      } catch (error) {
        // One bad restore must not abandon the ones queued behind it — that
        // was the old failure mode, where a single slow field silently took
        // every later setting down with it.
        warnSkippedRestore(field, String(error).split("\n")[0])
      }
    }
    await page
      .context()
      .close()
      .catch(() => {})
  })
}

// Preserve the existing platform value after accessibility font-resize tests.
registerSettingsGuard("@settings-fontResize", [
  {
    path: "/admin/settings/search_settings?keyword=accessibility_font_resize",
    field: "form_accessibility_font_resize",
  },
])

registerSettingsGuard("@settings", [
  { path: "/admin/settings/search_settings?keyword=changeable_options", field: "form_changeable_options" },
  { path: "/admin/settings/search_settings?keyword=allow_registration", field: "form_allow_registration" },
  { path: "/admin/settings/search_settings?keyword=allow_group_categories", field: "form_allow_group_categories" },
])

// createUser.feature's "Create a HRM user" needs this on temporarily (see
// that scenario's own comment) to make the manual-password field appear.
registerSettingsGuard("@settings-createUser", [
  {
    path: "/admin/settings/search_settings?keyword=admins_can_set_users_pass",
    field: "form_admins_can_set_users_pass",
  },
])

// sessionManagement.feature's two "Check session description..." scenarios
// toggle this between No and Yes to test the settings-toggle UI itself
// (the setting has no actual effect on session display in the current Vue
// frontend — see that file's own header comment).
registerSettingsGuard("@settings-relativeSessionAnnouncement", [
  {
    path: "/admin/settings/search_settings?keyword=allow_scheduled_announcements",
    field: "form_allow_scheduled_announcements",
  },
])

// forumShareInSessions.feature turns forum.share_forums_in_sessions on, then off again.
registerSettingsGuard("@settings-forumShareInSessions", [
  { path: "/admin/settings/forum", field: "form_share_forums_in_sessions" },
])

registerSettingsGuard("@settings-sessionManagement", [
  { path: "/admin/settings/search_settings?keyword=show_session_description", field: "form_show_session_description" },
])

// lpManualValidation.feature switches the highlight of the gradebook list view on and off.
registerSettingsGuard("@settings-lpManualValidation", [
  { path: "/admin/settings/gradebook", field: "form_gradebook_highlight_manual_validation" },
])

// toolLp.feature's two "Check the PDF export..." scenarios toggle this
// between No and Yes to exercise the LP list's PDF-export icon under both
// states. The prerequisite scenarios below do the same for
// form_show_prerequisite_as_blocked (both fields live on the same
// /admin/settings/lp page, so one guard entry per field is enough).
registerSettingsGuard("@settings-toolLp", [
  { path: "/admin/settings/lp", field: "form_hide_scorm_pdf_link" },
  { path: "/admin/settings/lp", field: "form_show_prerequisite_as_blocked" },
])

// toolGlossary.feature's "Enable glossary display in extra tools" scenario
// sets this to "Learning path" with no teardown in the original Behat file —
// same leaked-setting pattern already fixed for toolLp/sessionManagement.
registerSettingsGuard("@settings-toolGlossary", [
  { path: "/admin/settings/glossary", field: "form_show_glossary_in_extra_tools" },
])

// translateHtmlFallback.feature turns editor.translate_html on for all of
// its scenarios, and its "platform default" scenario additionally repoints
// language.platform_language at a language neither the viewer nor the test
// course uses, so that fallback tier is exercised deterministically instead
// of depending on whatever this instance's actual default happens to be.
//
// Uses the category pages (like @settings-toolLp/@settings-toolGlossary
// below), not search_settings?keyword=... (like @settings/@settings-createUser/
// @settings-sessionManagement above): confirmed live that keyword=... no
// longer pre-fills the "Palabra clave" search box on this Vue-rendered
// settings page — the URL param is silently ignored on load, leaving
// whatever field happened to be shown last (a real screenshot showed the
// Language category's own field still selected after navigating to
// keyword=translate_html) instead of a translate_html field ever
// appearing. The direct category page has no such dependency.
registerSettingsGuard("@settings-translateHtml", [
  { path: "/admin/settings/editor", field: "form_translate_html" },
  { path: "/admin/settings/language", field: "form_platform_language" },
])

// toolExerciseResultsPageConfiguration.feature turns this off then on, to check that the
// test form only shows the results page options when they can be saved.
registerSettingsGuard("@settings-exerciseResultsPage", [
  { path: "/admin/settings/exercise", field: "form_allow_quiz_results_page_config" },
])

// GeoGebra uses both existing HTML authoring switches. Restore them after its tests.
registerSettingsGuard("@settings-geogebra", [
  { path: "/admin/settings/editor", field: "form_enabled_insertHtml" },
  { path: "/admin/settings/editor", field: "form_enable_iframe_inclusion" },
])

registerSettingsGuard("@settings-finalExamAccessRule", [
  { path: "/admin/settings/exercise", field: "form_allow_final_exam_access_rule" },
])

// Same snapshot-before/restore-after intent as registerSettingsGuard() above,
// but for a single free-text <textarea> setting instead of a <select> —
// courseCatalogue.feature's "course_catalog_settings" field (CatalogSettingsSchema,
// rendered as a TextareaType on /admin/settings/catalog) has no
// .selectedOptions to read, so that helper's snapshot logic doesn't apply.
// The original Behat courseCatalogue.feature scenario left this setting
// permanently mutated (same leaked-setting class already fixed above for
// several other files) — restoring whatever value this box actually had
// before the scenario ran (confirmed live: blank on this shared box, but not
// hardcoding that — a different install could have a real configured value)
// keeps every other suite/session that depends on catalogue behavior
// unaffected once this file's scenarios finish.
//
// Needs an explicit bounded networkidle wait (not just domcontentloaded)
// before reading/writing the field: confirmed live that /admin/settings/catalog
// is a Vue SPA settings page whose form (including the "Save settings"
// button) only appears once its own settings fetch resolves — a plain
// page.goto() alone can still observe an empty textarea and 0 Save buttons.
function registerTextSettingsGuard(tag: string, path: string, field: string) {
  let snapshot: string | null = null
  let guardPage: Page | undefined

  async function settle(page: Page) {
    await page.waitForLoadState("domcontentloaded")
    await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {})
  }

  BeforeAll({ tags: tag }, async ({ browser, baseURL }) => {
    const page = await loginAsAdminOnFreshPage(browser, baseURL)
    guardPage = page
    await gotoReliably(page, path)
    await settle(page)
    snapshot = await page.locator(`#${field}`).inputValue()
  })

  AfterAll({ tags: tag }, async () => {
    if (!guardPage || snapshot === null) return
    const page = guardPage
    // Shares the SINGLE global teardown budget with every registerSettingsGuard()
    // above (see the long note there) — so it checks the same deadline and can be
    // starved by them even though its own restore is just one field. Whether it
    // gets skipped is therefore an ordering accident, which is exactly why the
    // skip has to be announced rather than silent.
    if (teardownBudgetExhausted()) {
      warnSkippedRestore(field, "shared teardown budget exhausted")
      await page
        .context()
        .close()
        .catch(() => {})
      return
    }
    try {
      // Bounded single attempt, same reasoning as registerSettingsGuard()'s
      // teardown above (gotoReliably's 5 x 30s can outlast the whole budget).
      await page.goto(path, { timeout: 10_000, waitUntil: "domcontentloaded" })
      await settle(page)
      await page.locator(`#${field}`).fill(snapshot, { timeout: 5_000 })
      await pressButton(page, "Save settings")
      await page.waitForLoadState("networkidle", { timeout: 3_000 }).catch(() => {})
    } catch (error) {
      warnSkippedRestore(field, String(error).split("\n")[0])
    }
    await page
      .context()
      .close()
      .catch(() => {})
  })
}

// courseCatalogue.feature's "Update catalogue settings..." scenario is the
// only place in this suite that mutates course_catalog_settings.
registerTextSettingsGuard("@settings-courseCatalogue", "/admin/settings/catalog", "form_course_catalog_settings")

// Wraps page.goto() for the settings BeforeAll/AfterAll loops specifically.
// Both hooks have now independently hit the SAME failure, despite two
// separate rounds of adjusting the wait BEFORE each goto() (domcontentloaded
// -> networkidle, applied first to AfterAll's post-Save wait, then to
// BeforeAll's own loop): "Navigation to X is interrupted by another
// navigation to Y" — a still-lagging navigation from an EARLIER step (a
// previous iteration's page load, or its Save-triggered redirect) hasn't
// actually finished by the time THIS iteration's goto() fires, even though
// the preceding wait already resolved. This app has documented background
// polling (notifications, chat presence — see loginAs()'s own comment
// elsewhere in this file) that can make `networkidle` resolve on a brief
// lull before a redirect chain is truly done, so neither domcontentloaded
// nor networkidle is a fully reliable "everything has settled" signal here.
//
// A first version of this just retried the goto() ONCE, immediately, right
// after catching the error. That wasn't enough either — a real CI run then
// showed "Navigation to allow_registration is interrupted by ANOTHER
// navigation to allow_registration" (same URL both times): a rejected
// goto() doesn't necessarily mean the browser fully cancelled that
// navigation at the frame level, so firing a new goto() to the same URL
// immediately can collide with the very attempt that just "failed". This
// version instead waits for whatever's CURRENTLY in flight to actually
// finish (`waitForLoadState("load")`, swallowed if it also errors — we only
// care that things go quiet, not what specifically was loading) before
// trying again, and allows a few attempts rather than exactly one, since
// there's no guarantee a single retry lands cleanly.
//
// Deliberately does NOT wait for networkidle after a successful goto: this
// helper is also used by every "I am on" step, and createUser.feature's
// "Create a HRM user" (settings enable + form + submit, with 1–2 interrupt
// retries on the post-Save jump to user_add.php) burned the entire 60s
// test budget on networkidle waits alone — the form submitted fine and
// subsequent HRM scenarios all passed, but the final "I should not see an
// error" assertion never got a chance to run. page.goto()'s default
// waitUntil:"load" is enough for the next step's own locator auto-wait /
// explicit "wait for the page..." steps to take over; the value of this
// helper is the interrupt-retry, not a second settle strategy.
// Tracks the last navigation's HTTP response, for "the response status code
// should be ..." below — module-scoped like lastFriendUserId elsewhere
// in this file, since step definitions don't share a return value with each
// other otherwise.
let lastNavigationResponse: import("@playwright/test").Response | null = null

// 2026-08-06: real CI failure (courseCatalogue.feature's "Create three
// courses for catalogue testing") threw "page.goto: net::ERR_ABORTED; maybe
// frame was detached?" navigating to "/admin/course-list?keyword=..." right
// after "And I press submit" -> "And I wait for the page to be loaded" on
// course_add.php's legacy redirect-on-save flow — the SAME lingering-
// previous-navigation race documented above ("is interrupted by another
// navigation"), just surfacing as Playwright's OTHER wording for a frame
// whose in-flight navigation got superseded, not Playwright's dedicated
// "browser/context closed" crash message (that one is a real, different,
// separately-documented signature elsewhere in this suite — see toolGroup.
// feature/adminChamiloOrgBlock.feature). The previous string match only
// covered one of the two phrasings this same race can throw, so this exact
// class of failure fell through to an immediate, non-retried throw on
// attempt 1 instead of getting the same retry treatment. Broadened rather
// than added as a second `if`, since the retry body below applies
// identically to both messages.
function isRetryableNavigationRace(error: unknown): boolean {
  const message = String(error)
  return (
    message.includes("is interrupted by another navigation") ||
    message.includes("maybe frame was detached") ||
    // Third wording of the SAME race, and the one that actually broke
    // specialCase1Sessions.feature's first scenario on CI:
    //   page.goto: net::ERR_ABORTED at .../course_home/redirect.php?cidReq=TESTINGCOURSEFR
    // Playwright only phrases it as "is interrupted by another navigation" when
    // it can NAME the interrupting URL. A HISTORY TRAVERSAL cancels a pending
    // cross-document navigation without giving it a URL to name, so the same
    // collision surfaces as a bare net::ERR_ABORTED and fell straight through
    // to `throw` on attempt 1 — no retry at all, despite the step already
    // going through gotoReliably().
    //
    // The traversal is real and sits in product code, not the test:
    // assets/vue/views/ctoolintro/Update.vue's onSendForm() finishes with
    // router.go(-1), and it only runs AFTER its update request resolves. The
    // preceding Gherkin steps cannot see that coming — the click sub-action
    // returns in ~28ms and "wait for the page to be loaded"
    // (domcontentloaded) resolves in ~1ms because the SPA never left the
    // document — so the scenario moves on, fires this goto, and ~690ms later
    // the save resolves and yanks history out from under it. This is exactly
    // what gotoReliably exists to absorb, so it belongs in the retry set
    // rather than being special-cased at the one call site that hit it.
    //
    // Scoped deliberately to ERR_ABORTED and nothing broader: a genuinely
    // unreachable host or a real load failure reports ERR_CONNECTION_REFUSED /
    // ERR_NAME_NOT_RESOLVED / ERR_EMPTY_RESPONSE etc., none of which match
    // here, so a real breakage still fails fast instead of being retried 5x.
    message.includes("net::ERR_ABORTED")
  )
}

async function gotoReliably(page: Page, path: string, maxAttempts = 5) {
  for (let attempt = 1; attempt <= maxAttempts; attempt++) {
    try {
      lastNavigationResponse = await page.goto(path)
      return
    } catch (error) {
      if (!isRetryableNavigationRace(error) || attempt === maxAttempts) {
        throw error
      }
      // A real CI failure (toolLp.feature, under CI's slower/loaded response
      // times vs local) still exhausted the previous 3 attempts: the
      // interrupting navigation was still in flight, so waitForLoadState
      // resolved against it near-instantly and the very next goto() raced
      // it again. A short fixed pause between attempts (on top of the
      // existing wait) gives that in-flight navigation more real wall-clock
      // room to actually finish settling before retrying, without needing
      // this to be airtight — it only has to outlast the interrupting
      // navigation often enough that 5 attempts don't run out first.
      await page.waitForLoadState("load").catch(() => {})
      await page.waitForTimeout(1000)
    }
  }
}

async function loginAsAdminOnFreshPage(browser: import("@playwright/test").Browser, baseURL?: string) {
  const page = await (await browser.newContext({ baseURL })).newPage()
  await page.goto("/login")
  // ":visible" — see loginAs()'s own comment: some installs render a hidden
  // duplicate login form (portal-style homepage) sharing the same ids.
  const username = process.env.PLAYWRIGHT_ADMIN_USERNAME || "admin"
  const password = process.env.PLAYWRIGHT_ADMIN_PASSWORD || username

  await page.locator("#login:visible").fill(username, { timeout: 10_000 })
  await page.locator("#password:visible").fill(password, { timeout: 10_000 })
  const signIn = page.locator("form.login-section__form button[type='submit']:visible")
  if (await signIn.isVisible().catch(() => false)) {
    await signIn.click({ timeout: 15_000 }).catch(() => {})
  } else {
    await page
      .locator('button:has-text("Sign in"), input[type="submit"][value="Sign in"]')
      .first()
      .click({ timeout: 15_000 })
  }
  // Same settle rule as loginAs(): leave /login, no networkidle (see comment there).
  await expect(page.locator('a[href="/logout"]')).toBeVisible({ timeout: 25_000 })
  return page
}

// pressButton()'s tiers each need to decide "does THIS locator apply" before
// falling through to the next one — but a plain `.count()` is an instant,
// non-retrying snapshot of the CURRENT DOM. A real CI failure showed why
// that's fragile: career.feature's "Edit a career" calls this right after
// filling the TinyMCE editor (setContentFromEditor), and the trace showed
// EVERY tier's queryCount happening within ~60ms of that call, all reporting
// 0 matches — including `[name="submit"]:visible`, on a button that
// definitely exists and definitely has that name. TinyMCE's own content-
// driven reflow (resizing itself, shifting whatever's below it) can make a
// perfectly real, normally-visible element transiently not-visible for a
// brief moment right after its content changes — and since `.count()` never
// retries, a tier check landing in that exact window permanently commits to
// the WRONG fallback (here: text-matching "submit" against a button whose
// actual visible label is "Edit", which can never match). `waitForSelector`
// with a short, bounded timeout gives each tier a brief grace period to
// settle before being ruled out, without meaningfully slowing down the
// normal case where a tier genuinely doesn't apply (labels not shaped like
// an id, e.g. "Sign in", still skip the id/name tiers entirely and never pay
// this cost).
async function isSoonVisible(locator: ReturnType<Page["locator"]>, timeoutMs = 2000): Promise<boolean> {
  try {
    await locator.first().waitFor({ state: "visible", timeout: timeoutMs })
    return true
  } catch {
    return false
  }
}

async function failIfLoginPage(page: Page, action: string): Promise<void> {
  // The logged-out homepage IS the login page (heading "Sign in" plus a
  // "Sign up" link). registration.feature's "I follow Sign up" is a real
  // starting action there, not a lost session.
  if (/sign in|sign up|register|forgot|registration|password/i.test(action)) {
    return
  }
  const lostSession = await page
    .getByText(/session details have been lost/i)
    .isVisible()
    .catch(() => false)
  const onLogin = await page
    .getByRole("heading", { name: "Sign in", exact: true })
    .isVisible()
    .catch(() => false)
  if (lostSession || onLogin) {
    throw new Error(`Cannot ${action}: the session was lost and the login page is showing.`)
  }
}

async function dismissBlockingUi(page: Page): Promise<void> {
  const toastClose = page.locator(".p-toast-close-button:visible")
  if ((await toastClose.count()) > 0) {
    await toastClose
      .first()
      .click({ timeout: 1_000 })
      .catch(() => {})
  }
  const cookieAccept = page.getByRole("button", { name: /^(Accept|Accepter)$/i })
  if (await cookieAccept.isVisible().catch(() => false)) {
    await cookieAccept.click({ timeout: 2_000 }).catch(() => {})
  }
  // Same "hide, don't rely on the click" treatment as the debug toolbar below,
  // for the same reason: real CI failure on testparkur.beeznest.com (platform
  // setting `cookie_warning` = Yes) showed the Accept click above is not
  // reliable enough on its own — `#chamilo-cookie-banner` is `fixed
  // inset-x-0 bottom-0`, and a settings-page "Save settings" click retried
  // for the full 15-minute @long-scenario budget with the call log repeating
  // "... subtree intercepts pointer events" the whole time, even though this
  // same function had already attempted the Accept click first. Hiding the
  // banner outright removes the intercepting element instead of depending on
  // a single click landing before the next action needs the space it covers.
  const cookieBanner = page.locator("#chamilo-cookie-banner")
  if ((await cookieBanner.count()) > 0) {
    await cookieBanner
      .evaluateAll((elements) => {
        elements.forEach((element) => {
          ;(element as HTMLElement).style.display = "none"
        })
      })
      .catch(() => {})
  }
  // The Symfony Web Debug Toolbar is dev-env chrome, not part of the app, but it
  // is position:fixed at the bottom of the viewport and intercepts the pointer
  // event for anything underneath it — which includes the submit button of any
  // dialog tall enough to reach down there.
  //
  // Real failure this fixes, reproduced locally against a dev box: toolForum.
  // feature's "Create a forum" dialog (title + rich-text description + six
  // checkboxes + two dates + an image picker) puts its "Create forum" button
  // right under the toolbar. pressButton()'s dialog-scoped tier clicks with no
  // force fallback, so the click retried for the FULL 90s test timeout, the call
  // log repeating `<div class="sf-toolbar-icon"> ... intercepts pointer events`.
  // Every scenario after it then failed in cascade for want of that forum.
  //
  // Hidden rather than removed: the toolbar carries the profiler token some
  // debugging reads, and display:none is enough to stop it capturing clicks.
  // Cheap on a prod-env box, where the element simply is not there.
  const debugToolbar = page.locator(".sf-toolbar")
  if ((await debugToolbar.count()) > 0) {
    await debugToolbar
      .evaluateAll((elements) => {
        elements.forEach((element) => {
          ;(element as HTMLElement).style.display = "none"
        })
      })
      .catch(() => {})
  }
}

async function clickFirstOrForce(locator: ReturnType<Page["locator"]>, page: Page): Promise<void> {
  const target = locator.first()
  const urlBeforeClick = page.url()
  try {
    await target.click({ timeout: 8_000 })
  } catch {
    // Before force-retrying, check whether the FIRST click already worked.
    //
    // Real CI failure (adminPlatformBlock.feature's "Open Reports catalog",
    // reported as `locator.click: Timeout 5000ms exceeded` — note 5000, i.e.
    // the force-retry below, not the 8s attempt above): the first click DID
    // land and did request the navigation, but /main/admin/reports_catalog.php
    // is a slow legacy page (measured 3.3-4.0s just to COMMIT on a warm box),
    // and Playwright's post-click signal barrier waits for that commit — so on
    // a loaded CI runner the 8s budget expires with the navigation still in
    // flight and click() throws even though nothing is actually wrong.
    //
    // `target` is a LOCATOR, so the retry re-resolves it against whatever
    // document is current by then — which is the destination page. That page's
    // own action bar carries a SELF-link with the identical accessible name
    // (Display::toolbarButton(get_lang('Reports catalog'), $baseUrl, ...) in
    // display.lib.php), so the retry force-clicked the destination's link to
    // itself, starting a SECOND ~4s load of the same page, which 5s could not
    // cover either. The test therefore failed on a navigation that had already
    // succeeded twice over. Confirmed NOT an overlay/intercept problem:
    // elementFromPoint at the link's centre returns the link itself.
    //
    // Waiting for the URL to change absorbs exactly that case. It is bounded,
    // and it only ADDS an early-success path: when the click genuinely did not
    // navigate, the URL never changes, the wait expires, and the original
    // dismiss + force-click behaviour runs unchanged.
    await page.waitForURL((url) => String(url) !== urlBeforeClick, { timeout: 5_000 }).catch(() => {})
    if (page.url() !== urlBeforeClick) {
      return
    }
    await dismissBlockingUi(page)
    await target.click({ force: true, timeout: 5_000 })
  }
}

async function syncTinymce(page: Page): Promise<void> {
  await page
    .evaluate(() => {
      const tinymce = (window as any).tinymce
      if (tinymce?.triggerSave) {
        tinymce.triggerSave()
      }
    })
    .catch(() => {})
}

async function pressButton(page: Page, label: string) {
  await failIfLoginPage(page, `press "${label}"`)
  await dismissBlockingUi(page)
  if ("Save" === label || "Save settings" === label) {
    await syncTinymce(page)
  }
  if (looksLikeIdentifier(label)) {
    // Same hidden-proxy-vs-visible-widget situation as resolveField() above
    // can apply to buttons too, hence :visible here as well.
    const byId = page.locator(`#${label}:visible`)
    if (await isSoonVisible(byId)) {
      await byId.first().click()
      return
    }
    const byName = page.locator(`[name="${label}"]:visible`)
    if (await isSoonVisible(byName)) {
      await byName.first().click()
      return
    }
  }
  // Prefer a visible PrimeVue dialog when one is open. Vue create/edit
  // dialogs often reuse the same accessible name as the toolbar button that
  // opened them (GradebookListView: "Add classroom activity" is both the
  // toolbar trigger AND the dialog submit). The toolbar button sits behind
  // the dialog mask and is not clickable; matching it first hangs the full
  // test timeout. Confirmed via toolAssessments.feature after the gradebook
  // Vue migration.
  //
  // Exclude TinyMCE's own role=dialog chrome (.tox-dialog / .tox-tbtn): a
  // real CI failure in toolPortfolio.feature's comment dialog showed
  // getByTitle("Save") resolving to TinyMCE's disabled toolbar Save button
  // (aria-disabled=true, title=Save) inside the PrimeVue dialog, then
  // click() retrying until the test timeout because that button is never
  // enabled. The real submit is a BaseButton, not a tox toolbar control.
  const openDialog = page.locator(".p-dialog:visible, [role='dialog']:visible:not(.tox-dialog)").last()
  if (await openDialog.count()) {
    const notToxOrDisabled = 'xpath=self::*[not(@aria-disabled="true") and not(contains(@class,"tox-tbtn"))]'
    const dialogExact = openDialog.getByRole("button", { name: label, exact: true }).locator(notToxOrDisabled)
    if (await isSoonVisible(dialogExact, 1000)) {
      await dialogExact.first().click()
      return
    }
    const dialogTitle = openDialog.locator(`button[title="${label}"]:not(.tox-tbtn):not([aria-disabled="true"])`)
    if (await isSoonVisible(dialogTitle, 1000)) {
      await dialogTitle.first().click()
      return
    }
    const dialogText = openDialog
      .locator("button", { hasText: new RegExp(`^\\s*${escapeRegExp(label)}\\s*$`) })
      .locator(notToxOrDisabled)
    if (await isSoonVisible(dialogText, 1000)) {
      await dialogText.first().click()
      return
    }
  }
  // Exact match first — `:has-text()` (the final fallback below) is a
  // SUBSTRING match, and a real bug surfaced by class.feature showed why
  // that's not safe as the only option: UsergroupList.vue has both a
  // page-header "Add a class" button and, inside its create dialog, a plain
  // "Add" submit button — "Add" is a substring of "Add a class", so
  // `button:has-text("Add")` matched BOTH, and `.first()` (DOM order)
  // silently picked the header button, which sits BEHIND the dialog's
  // backdrop and can never actually be clicked while the dialog is open
  // (confirmed via a real Playwright actionability timeout: "the backdrop
  // div intercepts pointer events", retried for the full test timeout).
  // `getByRole("button", { name, exact: true })` matches on accessible name
  // exactly, so "Add" no longer matches "Add a class". Tried `:text-is()`
  // first — surprisingly returned 0 matches even for the correct element
  // (PrimeVue's Button renders the label inside a <span> flanked by Vue's
  // `<!---->` comment placeholders for its unused icon/badge slots, which
  // apparently trips up Playwright's text-content normalization here) —
  // getByRole is also the more standard tool for "does this look like a
  // button with this exact name" in the first place.
  // Real bug found porting toolAgenda/toolAttendance: any page with a
  // TinyMCE editor above the real submit button can ALSO match "Save" (or
  // whatever) here — TinyMCE's own toolbar has a "Save" plugin button
  // (aria-label="Save", disabled by default via aria-disabled="true"
  // unless the save plugin is actually wired up), which sits earlier in
  // DOM order than the form's real submit button. Worse: the form's own
  // real Save/Update button is often a PrimeVue icon+label Button, which
  // (per the getByRole/exact-match limitation documented above) frequently
  // DOESN'T match {exact: true} at all — so the disabled TinyMCE button
  // ends up the ONLY exact match, not just the first among several.
  // `.first()` on that one-and-only match silently grabbed it and retried
  // the click for the full test timeout ("element is not enabled"),
  // never falling through to a tier that could find the real button.
  // Filtering out aria-disabled matches (self-referential XPath, since
  // Playwright locators can't filter on the matched element's OWN
  // attributes any other way) BEFORE deciding whether anything usable
  // exists — not just as a tie-breaker when there happen to be several
  // matches — is what actually avoids ever preferring a disabled decoy.
  const exact = page.getByRole("button", { name: label, exact: true })
  const enabledExact = exact.locator(
    'xpath=self::*[not(@disabled) and not(@aria-disabled="true") and not(contains(@class,"tox-tbtn"))]',
  )
  if (await isSoonVisible(enabledExact)) {
    // Prefer a NON-TOGGLE match when several buttons share the accessible name.
    //
    // This app's persistent sidebar-collapse control is a PrimeVue
    // ToggleButton that renders its state as the literal text "Yes"
    // (`<button aria-pressed="true" class="p-togglebutton ... app-sidebar...">`)
    // — a pre-existing i18n bug in the app, out of scope to fix here, but it
    // means EVERY page has a permanently-present button whose accessible name
    // is "Yes". "I press 'Yes'" is this suite's standard way to accept a
    // PrimeVue ConfirmDialog, so the two collide, and the sidebar toggle wins
    // `.first()` because it sits far earlier in DOM order (measured y=97 vs
    // the dialog's y=397).
    //
    // Real CI failure this fixes (specialCase1Sessions.feature's "Teardown
    // special case 1 sessions"): the delete icon was clicked, the confirm
    // dialog opened, "I press 'Yes'" collapsed the SIDEBAR instead of
    // confirming, the dialog stayed open, the session was never deleted, and
    // the step's own `not.toContainText("Present session")` then failed 15s
    // later still showing the row. Verified live by dumping every element whose
    // trimmed text is exactly "Yes" before and after opening the dialog: one
    // before (the toggle, aria-pressed="true"), two after (the toggle plus the
    // dialog's `p-confirmdialog` accept button, aria-pressed absent).
    //
    // Written as a TIE-BREAKER rather than a blanket `not(@aria-pressed)`
    // filter: if a scenario ever legitimately presses a real toggle button by
    // its label, the non-toggle set is empty and the original locator is used
    // unchanged, so that keeps working. The sibling exact-text-content tier
    // further below already excludes toggles for this same reason; this closes
    // the same hole in the role tier, which is the one that actually matched
    // here.
    const notToggle = enabledExact.locator("xpath=self::*[not(@aria-pressed)]")
    const target = (await notToggle.count()) > 0 ? notToggle : enabledExact
    await target.first().click()
    return
  }
  const exactSubmit = page.locator(`input[type="submit"][value="${label}"]`)
  if (await isSoonVisible(exactSubmit)) {
    await exactSubmit.first().click()
    return
  }
  // Real bug found porting toolAgenda's Vue calendar-event form: it has
  // both a plain "Add" submit button and an "Add reminder" button — the
  // getByRole exact tier above matches NEITHER (PrimeVue's icon-left Button
  // layout breaks {exact: true} the same way already documented above for
  // "Save"/fm-button, confirmed here too via a real DOM check: no
  // aria-label, clean textContent "Add", yet exact accessible-name
  // matching still returns 0) — so it falls through to here, where the
  // final blind `:has-text()` fallback would be a SUBSTRING match and
  // could pick "Add reminder" instead (same class.feature "Add"/"Add a
  // class" trap, just with getByRole unable to help this time). Filtering
  // by the button's own exact (trimmed, whitespace-normalized) text content
  // — not its computed accessible name — sidesteps the icon issue entirely
  // and reliably disambiguates.
  //
  // Second real bug, found porting toolDocument.feature: the app shell's own
  // persistent sidebar-collapse toggle (present on every page, `class=
  // "app-sidebar__button"`) is a PrimeVue ToggleButton whose current-state
  // label happens to render as literally "Yes" (confirmed via a live DOM
  // check: `<span class="p-togglebutton-label">Yes</span>`, likely a
  // mistranslated i18n key on the toggle itself — a pre-existing app bug,
  // out of scope to fix here) — so a blind textExact match for "I press
  // 'Yes'" (a PrimeVue confirm dialog's real Yes/No buttons, used all over
  // this suite) can match that unrelated sidebar toggle instead, which
  // sits BEHIND the dialog's own backdrop and can never be clicked while
  // open. Every real dialog action button in this app is a plain, non-
  // toggling button (no `aria-pressed`), while every PrimeVue ToggleButton
  // (the only other thing that could coincidentally share a button's exact
  // label) always carries `aria-pressed` — filtering those out keeps this
  // tier safe without needing to special-case "Yes" by name.
  const textExact = page
    .locator("button", { hasText: new RegExp(`^\\s*${escapeRegExp(label)}\\s*$`) })
    .locator(
      'xpath=self::*[not(@aria-pressed) and not(@disabled) and not(@aria-disabled="true") and not(contains(@class,"tox-tbtn"))]',
    )
  if (await isSoonVisible(textExact)) {
    await textExact.first().click()
    return
  }
  // jqGrid's own native add/edit/delete confirmation dialogs (navGrid's
  // built-in forms — toolAttendance/toolAnnouncement's delete flow, likely
  // others) render their action buttons as `<a role="button" class="fm-
  // button">`, not a real <button>/<input type=submit> — confirmed via a
  // real DOM inspection of the "Delete selected record(s)?" dialog
  // (jqGrid's del options), which the CSS-only final fallback below can
  // never match (it only ever looks at button/input elements). The exact
  // getByRole tier above ALSO misses it: fm-button renders an icon glyph
  // ahead of the label text (class "fm-button-icon-left"), which becomes
  // part of the computed accessible name and breaks an {exact: true} match
  // even though a non-exact getByRole (or this CSS selector) matches fine.
  const submitExact = page
    .locator('button[type="submit"]:not([disabled]):not([aria-disabled="true"]):not(.tox-tbtn)')
    .filter({ hasText: new RegExp(`^\\s*${escapeRegExp(label)}\\s*$`) })
  if (await isSoonVisible(submitExact, 1000)) {
    await submitExact.first().click()
    return
  }
  const fmButton = page.locator(`a.fm-button:has-text("${label}")`)
  if (await isSoonVisible(fmButton)) {
    await fmButton.first().click()
    return
  }
  // Not ported — new, for toolDocument.feature's icon-only toolbar buttons
  // (DocumentsList.vue's "New folder"/"New document"/"Upload" etc. — plain
  // `<button title="...">` with an icon and NO text content or aria-label
  // at all). Confirmed via a real run that even the exact getByRole tier
  // above doesn't resolve these reliably, so this targets the `title`
  // attribute directly rather than relying on accessible-name computation.
  const byTitle = page.locator(
    `button[title="${label}"]:not(.tox-tbtn):not([aria-disabled="true"]), a[title="${label}"]`,
  )
  if (await isSoonVisible(byTitle)) {
    await byTitle.first().click()
    return
  }
  // Last-resort, locale-independent fallback for legacy Admin/Settings
  // pages' "Save settings" button (src/CoreBundle/Resources/views/Admin/
  // Settings/actions.html.twig): a plain <button type="submit"> with no
  // id/name, whose translated {{ 'Save settings'|trans }} label every tier
  // above (and the final blind text fallback below) depends on — needed by
  // registerSettingsGuard()'s own restore step, confirmed live to hang
  // forever here whenever the admin session's interface language isn't
  // English (every text-based tier necessarily also fails in that case, so
  // this can only recover an otherwise-hung click, never mask a genuinely
  // wrong/missing button). The icon markup itself (mdi-content-save) is not
  // translated.
  const bySaveIcon = page.locator("button:has(.mdi-content-save)")
  if ("Save settings" === label && (await isSoonVisible(bySaveIcon))) {
    await bySaveIcon.first().click()
    return
  }
  // Exclude disabled/aria-disabled here too. A real hang in
  // toolExerciseAdmin.feature's "Try exercise": after answering, ExercisePlayerView
  // disables "Next question" while `isSavingAnswer` is true. Every exact/enabled
  // tier above correctly skips that button, then this last-resort `:has-text()`
  // matched it anyway and click() retried actionability until the full 90s test
  // timeout. The until-appears loop never got a second attempt.
  await page
    .locator(
      `button:has-text("${label}"):not([disabled]):not([aria-disabled="true"]):not(.tox-tbtn), input[type="submit"][value="${label}"]:not([disabled])`,
    )
    .first()
    .click()
}

When("I press {string}", async ({ page }, label: string) => {
  await pressButton(page, label)
})

// Ported from FeatureContext::iClickTheElement(): a plain CSS-selector click,
// first match (career.feature's row-action icons, e.g. "i.mdi-pencil").
//
// career.feature's delete/copy icons trigger a native `confirm()` (careers.php
// builds its jqGrid action links with a plain `onclick="if(!confirm(...))
// return false;"`, not a SweetAlert2 modal) and Playwright auto-dismisses any
// native dialog that has no handler attached *before* it fires — since the
// dialog opens synchronously inside this click, a handler registered by the
// separate later "I confirm the popup" step would always be too late. The
// only correct place to attach it is here, right before the click that may
// trigger one; `once` means it's a no-op for elements that don't.
// `:visible` here isn't a tie-breaker (contrast resolveField() above) — it's
// the wait condition itself. course.feature's "button.p-button-icon-only"
// also matches an always-present, permanently-hidden global modal close
// button (id="close-global-model") that happens to come first in the DOM on
// some pages. Without `:visible`, `.first()` locks onto that hidden button
// and Playwright's click retries for the full 60s waiting for IT to become
// visible (it never does) — even though the real, intended button (e.g. a
// course's "More actions" toggle) does render shortly after, just not
// instantly. Filtering the locator itself to `:visible` makes it dynamically
// re-resolve to whichever matching element is visible, so it naturally
// waits out the real button's render delay instead of being stuck on a
// decoy. Safe for career.feature's existing usage too — those icons are
// already visible the moment they're queried, so this changes nothing there.
Then("I click the {string} element", async ({ page }, selector: string) => {
  page.once("dialog", (dialog) => dialog.accept())
  // Same cookie-banner/debug-toolbar guard as pressButton()/"I follow ..." —
  // this step is a raw CSS-selector click with no dialog-scoped fallback of
  // its own, so it has no other chance to recover from either overlay
  // intercepting the pointer event.
  await dismissBlockingUi(page)
  await page.locator(`${selector}:visible`).first().click()
})

// Same click as "I click the {string} element", for a control that only some platforms have (an extra field the
// suite does not create): nothing happens when no visible element matches.
Then("I click the {string} element if it is present", async ({ page }, selector: string) => {
  await dismissBlockingUi(page)
  const target = page.locator(`${selector}:visible`).first()
  if (await target.count()) {
    await target.click()
  }
})

// Typing into a PrimeVue DatePicker leaves its panel open over the fields below it, and the
// panel intercepts every later click (specialCase2Registration's date of birth on /register).
// Escape only when the panel is open: inside a PrimeVue Dialog, Escape also closes the dialog.
When("I close the date picker", async ({ page }) => {
  const panel = page.locator(".p-datepicker-panel:visible")
  if ((await panel.count()) === 0) {
    return
  }
  await page.keyboard.press("Escape")
  await expect(panel).toHaveCount(0)
})

// For inputs whose id depends on the data (e.g. one autocomplete per student
// boss, id="student-boss-<id>-learner") and that have no name: "I fill in"
// only resolves fields by id or name. Typed key by key so autocompletes fire
// their search on input, as they do for a real user.
Then("I type {string} into the {string} element", async ({ page }, text: string, selector: string) => {
  const input = page.locator(`${selector}:visible`).first()
  await input.click()
  await input.pressSequentially(text)
})

// Not ported — new, for specialCase2TeacherTools.feature's Subscribe-view
// "Register" click (CourseUserSubscribeView.vue — the same Vue view
// toolUsers.feature's own extensive header comments already document as
// prone to stale-response/re-render races). A real CI-equivalent failure
// here (not just a guess): the plain click above retried for the FULL
// 15-minute @long-scenario budget, its own call log showing a
// `.p-datatable-mask` repeatedly intercepting the pointer event AND the
// button itself getting detached from the DOM mid-retry — i.e. the table
// kept re-rendering under the click rather than settling once. Reuses the
// existing clickFirstOrForce() helper (a bounded plain-click attempt, then
// a force-click past any intercepting overlay) so this same race resolves in
// ~13s instead of hanging for the rest of the scenario's time budget.
Then("I click the {string} element despite an overlay", async ({ page }, selector: string) => {
  await dismissBlockingUi(page)
  await clickFirstOrForce(page.locator(`${selector}:visible`), page)
})

// Not ported — new. Reloads the current page with a plain GET.
When("I reload the current page", async ({ page }) => {
  await gotoReliably(page, page.url())
})

// Not ported — new. The message list's own search box (MessageList.vue) has
// no `name` attribute, only a placeholder, so it isn't reachable through
// resolveField()'s id/name/label chain.
//
// Waits for the filtered response: until it arrives, the unfiltered rows are
// still on the page, so a row check right after the click can match a row the
// search is about to remove (toolExerciseNotification.feature isolates one
// notification among others with the same subject this way).
When("I search the inbox for {string}", async ({ page }, text: string) => {
  const searchBox = page.getByPlaceholder("Search")
  await searchBox.fill(text)
  const filtered = page.waitForResponse(
    (response) => response.url().includes("/api/messages?") && response.url().includes("search="),
  )
  await page.locator("form").filter({ has: searchBox }).getByRole("button", { name: "Search", exact: true }).click()
  await filtered
})

// New, for specialCase2TeacherTools.feature. The recipients of the Vue survey invitation form
// (SurveyInvitationsView.vue) are BaseCheckbox inputs named survey_user_<id>, labelled with the
// user's name: the name is the only thing a scenario knows.
When("I select the survey recipient {string}", async ({ page }, name: string) => {
  const recipient = page.locator("input[type='checkbox'][name^='survey_user_']").and(page.getByLabel(name)).first()
  await expect(recipient).toBeAttached({ timeout: 60000 })
  await recipient.check()
})

// Not ported — new, for specialCase2Registration.feature's diagnosis-form
// accordion. Each section header (`div.display-panel-collapse__header`) is
// a plain, non-interactive-looking <div> shared verbatim across all 9 cards
// — no unique class or id, only its own text tells them apart — so this
// scopes a raw CSS selector by visible text rather than resolving a link/
// button role the way "I follow ..." does (these headers are neither).
When("I click element {string} containing text {string}", async ({ page }, selector: string, text: string) => {
  await dismissBlockingUi(page)
  await page.locator(selector, { hasText: text }).first().click()
})

// Ported from FeatureContext::assertElementOnPage() as used via a raw CSS
// selector (Mink's "I should see the ... element" idiom) — specialCase1
// PlatformSettings.feature's own porting is the first user of this exact
// phrase in this suite. Auto-retrying (expect().toBeVisible()) rather than a
// one-shot count, since several of its callers assert this right after a
// setting save whose effect (e.g. a profile field newly becoming visible)
// only reflects once the next page has actually re-rendered.
Then("I should see the {string} element", async ({ page }, selector: string) => {
  await expect(page.locator(selector).first()).toBeVisible()
})

// The negative counterpart. Asserts on the first match rather than the count,
// so it reads as "this element is gone" for the callers that toggle a state and
// expect an icon or action to disappear without navigating.
//
// `.first()` is load-bearing, not cosmetic: without it a selector matching more
// than one element raises a strict-mode violation instead of asserting, which
// fails as a confusing harness error rather than a clean assertion.
Then("I should not see the {string} element", async ({ page }, selector: string) => {
  await expect(page.locator(selector).first()).toBeHidden()
})

// Ported from FeatureContext::iWaitForTheElementToAppear() — a bounded wait
// for a CSS selector to become visible, distinct from the id/name-based
// resolveField() cascade above (this is for arbitrary icons/markers, e.g.
// "i.mdi-chart-box"/"i.mdi-heart-plus", not form fields). Default Playwright
// expect() timeout (15s, see playwright.config.ts) applies.
When(/^(?:|I )wait for the element "([^"]*)" to appear$/, async ({ page }, selector: string) => {
  await expect(page.locator(selector).first()).toBeVisible()
})

// Not ported — new, for the SPA route-change trap documented in CLAUDE.md: a
// router.push() fires no navigation event, so "I wait for the page to be
// loaded" resolves against the OLD route and the next step reads the previous
// view's state. Two views that differ only by a query parameter (the Users
// tool's Learners/Teachers tabs) look identical while the switch is pending,
// so the query string is the only signal that cannot lie. Real failure: a
// scenario pressed "Teachers", clicked "Add" before the push landed, and
// registered its user as a LEARNER — silently, with every assertion passing.
When(/^(?:|I )wait for the URL to contain "([^"]*)"$/, async ({ page }, fragment: string) => {
  await page.waitForURL((url) => String(url).includes(fragment))
})

// Not ported — new, for the selection column of a BaseTable. Naming the row by
// its own text ("I click the ... icon in the row for ...") stays the safer
// default, but a selection checkbox is exercised on lists whose contents are
// not fixed — a page of available users, say — where the point is only that
// SOME row toggles, and hardcoding a username there ties the test to one box's
// seed data. The position is 1-based, like a Gherkin table's own rows.
When("I click the checkbox in table row {int}", async ({ page }, position: number) => {
  await page
    .locator(".p-datatable tbody tr")
    .nth(position - 1)
    .locator('input[type="checkbox"]')
    .first()
    .click()
})

// Ported from FeatureContext::iWaitUpToSecondsForTheElementToAppear() — same
// as above with an explicit, longer timeout for slower-to-render elements
// (e.g. TinyMCE's own ".tox-tinymce" toolbar, which only mounts after its
// JS bundle initializes).
When(
  /^(?:|I )wait up to (\d+) seconds for the element "([^"]*)" to appear$/,
  async ({ page }, seconds: string, selector: string) => {
    await expect(page.locator(selector).first()).toBeVisible({ timeout: Number(seconds) * 1000 })
  },
)

// Not ported — new, for toolAnnouncement.feature's bulk-delete flow
// (jqGrid's own "select all" header checkbox, `#cb_<gridName>`). A real CI
// run showed the previous approach — a blind "I click the ... element" on
// the header `<th>`, relying on jqGrid's own click delegation to toggle
// the checkbox inside it — occasionally not actually checking the row
// (cold jqGrid bootstrap timing, same general class of issue already
// documented for career.feature's jqGrid): the delete flow then showed a
// "Please, select row" warning dialog instead of the real delete
// confirmation, and everything downstream failed confusingly. This clicks
// the real checkbox input directly and asserts it's actually checked
// (auto-retrying) before returning, so a failed toggle fails LOUDLY right
// here instead of cascading into a wrong-dialog mess several steps later.
Then("I select all rows in the {string} grid", async ({ page }, gridName: string) => {
  // Even after that fix, a real CI run showed the SAME "Please, select row"
  // warning again — turns out clicking+verifying the header checkbox alone
  // isn't enough. jqGrid loads its row data via its own AJAX call, separate
  // from and after the initial page load; clicking the header checkbox
  // before that AJAX response has rendered any `<tbody>` rows toggles the
  // checkbox's own visual state (querying it in isolation, as the previous
  // fix did, sees exactly this and reports "success") but has nothing to
  // actually select — jqGrid's internal selected-row bookkeeping stays
  // empty regardless, since it never propagates to rows that didn't exist
  // yet at click time. Confirmed locally: with rows already loaded, every
  // row's own checkbox correctly ends up checked; the fix is to wait for at
  // least one real data row to exist FIRST (the actual "grid is ready"
  // signal), not just for the header checkbox's own state.
  await page.locator(`#${gridName} tbody input[type="checkbox"]`).first().waitFor({ state: "attached" })
  const checkbox = page.locator(`#cb_${gridName}`)
  await checkbox.click()
  await expect(checkbox).toBeChecked()
})

// Not ported — new, for pages with real pre-existing data alongside whatever
// a scenario creates (e.g. class.feature's /admin/usergroups: the shared dev
// box already has other classes). A blind `.first()` (as "I click the ...
// element" above does, safe for career.feature since careers.php had zero
// pre-existing rows) picks whatever row the table happens to sort first —
// confirmed the hard way: class.feature's "Delete a class" scenario deleted
// a real, unrelated, pre-existing "Another Class" row instead of its own,
// because that row sorted before it. Scoping the click to the table row
// that actually contains our own row's identifying text avoids this
// entirely — use this instead of "I click the ... element" on any page
// where other rows might already exist. Also registers the same native-
// dialog handler as "I click the ... element" (courseCategory.feature's
// delete icon triggers a native confirm(), same as career.feature's) — a
// no-op for class.feature's PrimeVue ConfirmDialog usage, which never fires
// a native dialog.
//
// Real CI failure: courseCatalogue.feature's cleanup scenario calls this
// step 3 times in a row (once per course) — `page.once` only removes a
// listener once ITS event actually fires, so when the underlying page never
// triggers a native dialog (PrimeVue-only, as above), all 3 registrations
// stay attached simultaneously. If a genuine native dialog does eventually
// fire once (e.g. a `beforeunload` prompt from navigating away), Playwright
// invokes every still-registered listener for it, not just one — the first
// to call `.accept()` succeeds and every other throws "Cannot accept dialog
// which is already handled!". The dialog IS handled correctly either way,
// so swallowing that specific race is safe.
Then("I click the {string} icon in the row for {string}", async ({ page }, selector: string, rowText: string) => {
  page.once("dialog", (dialog) => dialog.accept().catch(() => {}))
  // Prefer an exact cell/link match. A substring `hasText` match is how
  // toolExerciseAdmin.feature's "Teacher checks exercise results" opened
  // "Exercise 1 - Copy" (created by "Duplicate exercise") instead of
  // "Exercise 1" — Copy has no student attempt, so the report stayed on
  // "Attempts: 0" / "No attempts found".
  const exactRow = page.locator("tr").filter({ has: page.getByText(rowText, { exact: true }) })
  if (await isSoonVisible(exactRow.locator(selector), 2000)) {
    await exactRow.locator(selector).first().click()
    return
  }
  await page.locator("tr", { hasText: rowText }).locator(selector).first().click()
})

// Not ported — new, for toolExerciseAccessConditions.feature: a new test is visible or hidden
// depending on the platform's default visibility on creation, so "make it visible" only clicks
// Activate when the test is hidden.
Then(
  "I click the {string} icon in the row for {string} if it is visible",
  async ({ page }, selector: string, rowText: string) => {
    const icon = page
      .locator("tr")
      .filter({ has: page.getByText(rowText, { exact: true }) })
      .locator(selector)
    if (await isSoonVisible(icon, 5000)) {
      await icon.first().click()
    }
  },
)

// Not ported — new, for toolExerciseQti2Import.feature (#1377): checks that a value sits on the
// same <tr> as a label, e.g. that the imported matching item "France" is associated with "Paris"
// in the question preview table. A page-wide "I should see" can't tell that apart from the list
// of options rendered just above the table.
Then("the row for {string} should contain {string}", async ({ page }, rowText: string, expected: string) => {
  const row = page.locator("tr").filter({ has: page.getByText(rowText, { exact: true }) })
  await expect(row.first()).toContainText(expected)
})

// Not ported — new, for toolExerciseListExamMode.feature: checks that a value is absent from the
// row of one item while other rows of the same page may legitimately show it (the exercise list
// shows "Latest attempt : 100 %" for a normal test next to the exam mode test that must not).
// The row must be visible first, or a missing row would make the check pass for nothing.
Then("the row for {string} should not contain {string}", async ({ page }, rowText: string, unexpected: string) => {
  const row = page.locator("tr").filter({ has: page.getByText(rowText, { exact: true }) })
  await expect(row.first()).toBeVisible()
  await expect(row.first()).not.toContainText(unexpected)
})

// Not ported — new, for toolExerciseHideQuestionType.feature: the exercise player and the result page
// write "Question 1 · Unique answer" above each question, and the middle dot separates the number from
// the question type in every language. The label of the type itself depends on the learner's language
// (acostea is fr_69 on some dev instances, so "Unique answer" reads "Question à réponse unique"), so
// the dot is what tells whether the type is shown. The label must be visible first, or a missing
// question would make the negative check pass for nothing.
async function exerciseQuestionLabel(page: Page, position: number) {
  const label = page.locator(".exercise-question-label").nth(position - 1)
  await expect(label).toBeVisible({ timeout: 30000 })

  return label
}

Then("the label of question {int} should show its type", async ({ page }, position: number) => {
  await expect(await exerciseQuestionLabel(page, position)).toContainText("·")
})

Then("the label of question {int} should not show its type", async ({ page }, position: number) => {
  await expect(await exerciseQuestionLabel(page, position)).not.toContainText("·")
})

Then("the question text should be at least as large as the answers", async ({ page }) => {
  const question = page.locator("article").filter({ has: page.locator(".exercise-question-label") })
  const title = question.locator("h2.exercise-runtime-html")
  const description = question.locator("h2.exercise-runtime-html + div.exercise-runtime-html p")
  const answers = question.locator("label:has(input[type='radio']) > .exercise-runtime-html")

  await expect(title).toBeVisible()
  await expect(description).toHaveText("Read the question carefully.")
  await expect(answers).toHaveCount(2)

  const fontSize = (element: Element) => Number.parseFloat(getComputedStyle(element).fontSize)
  const bodyFontSize = await page.locator("body").evaluate(fontSize)
  const answerFontSize = await answers.first().evaluate(fontSize)

  expect(answerFontSize).toBe(bodyFontSize)
  expect(await title.evaluate(fontSize)).toBeGreaterThanOrEqual(answerFontSize)
  expect(await description.evaluate(fontSize)).toBe(answerFontSize)
})

// Not ported — new, for toolExerciseReadOnlySession.feature: hiding the "Start test" button is not
// enough, the server must refuse the attempt too, or the learner reaches the test by opening the
// /player URL. Called from an exercise overview page (/resources/exercise/{node}/{id}/overview?cid=..),
// it asks the runtime API to start an attempt in that same context, with the browser's session. The
// Origin header is what CsrfProtectionListener checks on a POST.
Then("starting the exercise of this page should be refused with {string}", async ({ page }, message: string) => {
  const url = new URL(page.url())
  const match = url.pathname.match(/\/resources\/exercise\/\d+\/(\d+)\/overview/)
  expect(match, `not an exercise overview page: ${url.pathname}`).toBeTruthy()
  const response = await page.request.post(`/api/exercise/runtime/${match![1]}/attempt${url.search}`, {
    data: {},
    headers: { Accept: "application/json", Origin: url.origin },
  })
  expect(response.status()).toBe(403)
  expect(await response.text()).toContain(message)
})

// Not ported — new, for toolExerciseQti2Import.feature (#1377): saves the file behind a link
// of a table row (e.g. the exercise list's "Export QTI2" icon, an <a> to /api/exercise/{id}/qti2-export)
// so a later step can upload it again. The file is fetched with the page's own session rather than
// through a browser download, which the link (no download attribute) doesn't always trigger. The
// path is relative to the repository root; var/test-results/ is already gitignored.
When(
  "I save the file linked by the {string} icon in the row for {string} as {string}",
  async ({ page }, selector: string, rowText: string, filePath: string) => {
    const row = page.locator("tr").filter({ has: page.getByText(rowText, { exact: true }) })
    const href = await row.locator(selector).first().getAttribute("href")
    expect(href, `no link "${selector}" in the row for "${rowText}"`).toBeTruthy()
    const response = await page.request.get(new URL(href as string, page.url()).toString())
    expect(response.status()).toBe(200)
    const target = path.join(repoRoot, filePath)
    fs.mkdirSync(path.dirname(target), { recursive: true })
    fs.writeFileSync(target, await response.body())
  },
)

// Not ported — new, for toolExerciseQti2Import.feature (#1377): checks the question preview of the
// exercise question list for a fill in blanks question: each blank must appear in brackets in the
// rendered text and as its own row of the "Blank" table (so 3 blanks were imported, not merged).
Then(
  "the fill in blanks preview should show {string}, {string} and {string}",
  async ({ page }, first: string, second: string, third: string) => {
    const preview = page.locator("article").filter({ has: page.getByText("Blanks: 3", { exact: true }) })
    await expect(preview.first()).toBeVisible()
    for (const blank of [first, second, third]) {
      await expect(preview.first()).toContainText(`[${blank}]`)
      await expect(preview.first().locator("code").getByText(blank, { exact: true })).toBeVisible()
    }
  },
)

// Not ported — new, for toolExerciseQti2Import.feature (#1377): the legacy QTI2 export entry
// points (admin.php?action=exportqti2&questionId= and exercise.php?action=exportqti2&exerciseId=)
// must only export a question/exercise of the current course. The ids are read from the question's
// "Edit" link on the current question list (/resources/exercise/{node}/{exercise}/questions/{question}/edit);
// each course code is resolved to its id through the course redirect, like "I am on course {string} homepage".
Then(
  "the QTI2 export of the question {string} should work in course {string} but be refused in course {string}",
  async ({ page }, questionTitle: string, ownCourse: string, otherCourse: string) => {
    const row = page.locator("tr").filter({ has: page.getByText(questionTitle, { exact: true }) })
    const editHref = await row.locator("a[href*='/questions/'][href*='/edit']").first().getAttribute("href")
    const ids = /\/resources\/exercise\/\d+\/(\d+)\/questions\/(\d+)\/edit/.exec(editHref ?? "")
    expect(ids, `no edit link for "${questionTitle}"`).not.toBeNull()
    const [, exerciseId, questionId] = ids as RegExpExecArray

    const courseId = async (code: string): Promise<string> => {
      await gotoReliably(page, `/main/course_home/redirect.php?cidReq=${encodeURIComponent(code)}`)
      const match = /\/course\/(\d+)\//.exec(new URL(page.url()).pathname) ?? /[?&]cid=(\d+)/.exec(page.url())
      expect(match, `course id of ${code} not found in ${page.url()}`).not.toBeNull()
      return (match as RegExpExecArray)[1]
    }
    const exportUrls = (cid: string) => [
      `/main/exercise/admin.php?cid=${cid}&sid=0&action=exportqti2&questionId=${questionId}`,
      `/main/exercise/exercise.php?cid=${cid}&sid=0&action=exportqti2&exerciseId=${exerciseId}`,
    ]
    const isZip = (body: Buffer) => body.length > 4 && "PK" === body.subarray(0, 2).toString("latin1")

    const ownId = await courseId(ownCourse)
    for (const url of exportUrls(ownId)) {
      const response = await page.request.get(url)
      expect(response.status(), url).toBe(200)
      expect(isZip(await response.body()), `${url} should return a zip`).toBe(true)
    }
    const otherId = await courseId(otherCourse)
    expect(otherId).not.toBe(ownId)
    for (const url of exportUrls(otherId)) {
      const response = await page.request.get(url)
      const body = await response.body()
      expect(isZip(body), `${url} must not export another course's content`).toBe(false)
      // api_not_allowed() renders the usual "not allowed" page.
      expect(body.toString("utf8"), url).toContain("You are not allowed to see this page")
    }
  },
)

// Not ported — new, for toolGroup.feature's group_category action icons
// (edit/create-groups/delete). Unlike a group ROW (a real `<tr>`), a
// category's own header is a `<div class="page-header section-header">`
// (the title) with its action icons as SIBLING `<a>` elements, both inside
// a shared `<div class="p-toolbar-group-start p-toolbar-group-left">` —
// confirmed via a real DOM dump; the existing row-scoped step above can't
// find anything here since there's no enclosing `<tr>` at all.
Then(
  "I click the {string} icon in the group category header for {string}",
  async ({ page }, selector: string, categoryText: string) => {
    // CourseGroupListView.vue: each category is an <article> whose SectionHeader holds its title and buttons.
    await page
      .locator("article")
      .filter({ has: page.getByRole("heading", { name: categoryText, exact: true }) })
      .locator(".section-header")
      .locator(selector)
      .first()
      .click()
  },
)

// Not ported — new, for toolLink.feature (and any other page laying its list
// out as cards rather than a `<table>`). Same row-scoping intent as the step
// above, but matches the card by its own EXACT title (not a substring
// "hasText"), so a card is never picked through a longer title that contains
// it. Rescoped from link.php's `<div class="card">` to the Vue links tool
// (LinksList.vue, confirmed live): link.php now only redirects there. Each
// category is a `.p-card` and each link an `<li>` INSIDE a card (its
// category's, or the "General" one), so the category card also has its links'
// headings and buttons. The innermost match (`.last()`) is the item itself.
Then("I click the {string} icon in the card for {string}", async ({ page }, selector: string, cardText: string) => {
  page.once("dialog", (dialog) => dialog.accept())
  await page
    .locator("li, .p-card")
    .filter({ has: page.getByRole("heading", { name: cardText, exact: true }) })
    .last()
    .locator(selector)
    .first()
    .click()
})

// Rescoped for the Vue forum tool, keeping both step phrases (toolForum.feature
// is their only caller). The legacy Twig list these used to target is gone:
// public/main/forum/'s own pages were removed or only redirect, and the course tool link
// resolves to /resources/forum/{nodeId}/ (src/CoreBundle/Tool/Forum.php).
//
// The Vue list has no `.card`-style hook at all — every class on it is a
// Tailwind utility, so there is nothing stable to filter on. What IS stable is
// the semantics, confirmed by a live DOM dump: ForumCardList renders each
// category as a `<section>` whose own title is its `<h2>`, and each forum as an
// `<article>` whose own title is its `<a>`. Hence `getByRole` rather than
// `getByText` for a forum — the exact same title string also appears in the
// category's "forums in this category" summary, and getByText would match both,
// putting two `<article>`s in the filter.
//
// Scoping stays load-bearing for the same reason as before: the action icons are
// icon-only `<button title="Delete">` elements, and every category and forum on
// the page renders its own identically-titled one. Pass the selector as
// `button[title="..."]` (the title is the only identifier these carry).
//
// clickFirstOrForce, not a bare click(): in a dev-env run the Symfony debug
// toolbar overlays the bottom of the viewport and intercepts the pointer event
// on any row that scrolls under it — observed as
// `<div class="sf-toolbar-icon"> ... intercepts pointer events` while driving
// this exact list. The force retry inside that helper absorbs it.
Then("I click the {string} icon for the forum {string}", async ({ page }, selector: string, forumTitle: string) => {
  page.once("dialog", (dialog) => dialog.accept())
  const scope = page.locator("article").filter({ has: page.getByRole("link", { name: forumTitle, exact: true }) })
  await clickFirstOrForce(scope.locator(selector), page)
})

Then(
  "I click the {string} icon for the forum category {string}",
  async ({ page }, selector: string, categoryTitle: string) => {
    page.once("dialog", (dialog) => dialog.accept())
    const scope = page
      .locator("section")
      .filter({ has: page.getByRole("heading", { name: categoryTitle, exact: true }) })
    await clickFirstOrForce(scope.locator(selector), page)
  },
)

// Not ported — new, for toolNotebook.feature. PrimeVue's <Card> (used by
// NotebookListView.vue) renders `class="p-card ..."`, a single class token —
// not a substring match for ".card", so the step above can't find these at
// all (confirmed live). Also genuinely needed, not just a selector nuance:
// the shared dev box always has other real notebook entries alongside
// whatever this feature creates, so a blind "I click the ... element"
// .first() would silently act on an unrelated pre-existing note instead of
// this scenario's own one (same trap class.feature's own header comment
// documents). Scopes by the card's own `data-type="notebook"` marker
// (NotebookListView.vue sets this on every BaseCard) filtered to the one
// containing the given exact title text.
Then(
  "I click the {string} icon in the notebook entry for {string}",
  async ({ page }, selector: string, entryTitle: string) => {
    page.once("dialog", (dialog) => dialog.accept())
    await page
      .locator("[data-type='notebook']")
      .filter({ has: page.getByText(entryTitle, { exact: true }) })
      .locator(selector)
      .first()
      .click()
  },
)

// Not ported — new, for toolLp.feature's "Add document to LP" scenario. Real
// CI failure root-caused (not guessed): course TEMP's LP list is genuinely
// never empty on the shared dev box — toolGlossary.feature's own "Create
// Learning path named Glossary in course TEMP" scenario creates an LP titled
// "Glossary" on every run with no teardown, so it accumulates (confirmed via
// a direct DB query: 6 stray rows in c_lp titled "Glossary" from a single
// day's runs). "I follow 'Edit learnpath'" resolves via the shared step's
// a[title=]:visible tier and clicks the FIRST such icon in DOM order, which
// isn't guaranteed to be the LP this scenario just created — confirmed live
// the new document ends up attached to whichever LP happened to sort first
// (a pre-existing "Glossary" one), not "LP 1", leaving "LP 1" itself with
// zero items. That is the actual root cause of a real "Enter LP" scenario
// failure downstream (its runtime view for "LP 1" has nothing to show,
// because "Document 1" was never added to it). Same fix shape as the
// card/notebook-entry steps above: scope the click to the LP's own panel
// (`.lp-panel`, LpRowItem.vue), matched by its exact title text, so this
// scenario is correct regardless of how many other LPs already exist.
Then("I click the {string} icon in the LP panel for {string}", async ({ page }, selector: string, lpTitle: string) => {
  await page
    .locator(".lp-panel")
    .filter({ has: page.getByText(lpTitle, { exact: true }) })
    .locator(selector)
    .first()
    .click()
})

// Not ported — new, for toolLp.feature's "Delete a LP category" scenario.
// Same ambiguity class as the LP-panel step above, applied to categories:
// "i.mdi-dots-vertical" unscoped would hit the FIRST category's menu icon in
// DOM order, not necessarily "LP category 1"'s own one, if the shared dev
// box ever has more than one LP category in course TEMP. LpCategorySection.vue
// renders each category as its own `<header>` containing both the category
// title (`<h2>`) and its "More actions" dots-vertical icon, so scoping to the
// header containing the exact category title is collision-proof the same way.
Then(
  "I click the {string} icon in the LP category header for {string}",
  async ({ page }, selector: string, categoryTitle: string) => {
    await page
      .locator("header")
      .filter({ has: page.getByText(categoryTitle, { exact: true }) })
      .locator(selector)
      .first()
      .click()
  },
)

// Not ported — new, for toolGlossary.feature's "Create Learning path named
// Glossary in course TEMP" scenario. Without this, the LP created here was
// never cleaned up (confirmed live: 6 stray "Glossary" LPs had accumulated
// in c_lp from repeated runs before this fix), which is what broke
// toolLp.feature's own "Add document to LP" scenario downstream — see the
// step above for the full chain. Deletes by the LP's own numeric id
// (extracted from the current URL, `/resources/lp/<node>/<iid>/...`, right
// after "Continue" lands on the builder), not by title: titles aren't
// unique here (this suite's own convention allows creating a second
// "Glossary" LP fine), so a title-based delete could hit the WRONG one.
// `.lp-panel[data-lp-id="..."]` (confirmed live via a real DOM dump) is
// exact and collision-proof regardless of how many same-titled LPs exist.
// Each panel actually renders TWO "More actions" buttons (LpRowItem.vue's
// desktop button plus a `.lp-panel__mobile-dropdown` duplicate for narrow
// viewports) — `:visible` picks whichever one is actually shown at the
// current viewport, confirmed live (a plain, unfiltered locator throws a
// strict-mode "resolved to 2 elements" error).
Then("I delete the learning path I just created", async ({ page }) => {
  const match = page.url().match(/\/resources\/lp\/\d+\/(\d+)\//)
  if (!match) {
    throw new Error(`Could not find a learning path id in the current URL: ${page.url()}`)
  }
  const lpId = match[1]
  await gotoReliably(page, "/main/course_home/redirect.php?cidReq=TEMP")
  await page.getByRole("link", { name: "Learning paths", exact: true }).first().click()
  // Real CI failure: an unbounded `waitForLoadState("networkidle")` here can hang for the
  // whole test timeout if this app's own persistent background polling never lets
  // networkidle resolve — the same class of hang already documented (and fixed) for
  // toolGroup.feature's "wait for the page to be loaded when ready" step. Bounded +
  // tolerant of a timeout, same pattern as "I wait for the page content to settle".
  await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {})
  const panel = page.locator(`.lp-panel[data-lp-id="${lpId}"]`)
  await panel.locator('button[title="More actions"]:visible').first().click()
  await page.getByText("Delete", { exact: true }).click()
  await page
    .locator(".p-confirmdialog, [role='alertdialog']")
    .getByRole("button", { name: /Yes|Delete/i })
    .first()
    .click()
  await expect(panel).toHaveCount(0)
})

// Not ported — new, for toolDocument.feature's own cleanup scenarios
// specifically (deleting several test-created documents back to back). A
// real CI run (twice, with a different document missing each time) showed
// a row genuinely absent by the time its own delete step ran, even though
// nothing in THIS feature's own scenarios removes it early — most likely
// cross-file worker interference on the same shared "TEMP" course's
// Documents tool (e.g. course.feature's own "Make sure the documents tool
// is available" check runs concurrently, in a different worker, against
// the exact same course). Since these particular steps exist purely to
// clean up this feature's own test data (the actual delete FLOW is already
// covered by "Search for ... and delete it" above), skip gracefully
// instead of hanging for the full test timeout when the row is already
// gone for any reason — the end state ("row X no longer present") is the
// same either way.
Then("I delete the document {string} if present", async ({ page }, rowText: string) => {
  const row = page.locator("tr", { hasText: rowText })
  // The Documents table is filled by an async request that lands after "the page is loaded": a bare count() right away
  // read zero rows, skipped the delete and left the document behind on every run. Give the row a bounded time to
  // show up before deciding it is absent (an absent row then costs this wait, nothing more).
  await row
    .first()
    .waitFor({ state: "visible", timeout: 10_000 })
    .catch(() => {})
  if ((await row.count()) === 0) {
    return
  }
  await row.getByTitle("Delete").first().click()
  await pressButton(page, "Yes")
  await expect(page.locator("body")).not.toContainText(rowText)
})

// Not ported — new, for specialCase1PlatformSettings.feature's "Tear down"
// scenario's own cleanup of "Order By Id Test Session" (created by "Add
// minimal session extra fields", the scenario right before this one in the
// same file). That scenario has a real, unresolved, real-CI-only "browser
// has been closed" crash (2026-08-06, never reproduced locally — see its own
// header comment) but can't be @skip'd: specialCase1Sessions.feature hard-
// depends on the session extra fields it creates. If it ever crashes BEFORE
// actually creating "Order By Id Test Session", Tear down's own cleanup step
// used to fail outright trying to click a delete icon in a row that was
// never created, compounding one real-CI crash into two reported failures.
// Reuses the exact "if present" guard convention from "I delete the
// document ... if present" above so Tear down keeps working either way:
// still cleans up a stray session left behind by an earlier partial/crashed
// run, but no longer fails when there isn't one.
Then("I delete the session {string} if present", async ({ page }, sessionName: string) => {
  const row = page.locator("tr").filter({ has: page.getByText(sessionName, { exact: true }) })
  // Bounded wait before the count() below decides "absent". /admin/session-list
  // is a Vue page whose table body arrives from its own async data request,
  // well after the "I wait for the page to be loaded" (domcontentloaded) step
  // that normally precedes this one — so a bare, instantaneous count() can read
  // 0 for a row that renders a moment later and silently skip a session that
  // really does exist. Confirmed exactly that: a teardown run reported PASS
  // while leaving "Past session" behind, even though loading the same URL by
  // hand rendered the row (with its delete icon) within ~3s.
  // Swallowing the rejection is the whole point — a genuinely absent session
  // must still fall through to the early return below rather than throw, which
  // is this step's entire reason for existing. Strictly more patient than the
  // previous bare count(), so it cannot regress a case that already worked;
  // same reasoning as isSoonVisible() in pressButton().
  await row
    .first()
    .waitFor({ state: "visible", timeout: 5000 })
    .catch(() => {})
  if ((await row.count()) === 0) {
    return
  }
  // Two attempts, each: click the row's delete control, WAIT FOR THE DIALOG
  // ITSELF, then click that dialog's accept button, then check the row really
  // went. Retrying is what makes this robust — the previous version had no way
  // to notice that its own confirm click had missed.
  //
  // Real CI + locally-reproduced failure ("Teardown special case 1 sessions"):
  // the dialog ended up CLOSED with the session still listed, i.e. something
  // dismissed the dialog without confirming. Two distinct traps combine here:
  //
  // 1. Resolving the accept button THROUGH a `.last()` of a currently-empty
  //    set. The old code built `.p-confirmdialog:visible, .p-dialog:visible`
  //    then `.last()` then `.getByRole(...)` and waited on that chain, at a
  //    moment when the dialog had not been inserted yet (it animates in behind
  //    `p-overlay-mask-enter-active`). Waiting for the DIALOG first, and only
  //    then querying inside it, removes that whole class of problem.
  // 2. Falling back to `pressButton(page, "Yes")`. Every page in this app
  //    carries a permanently-visible sidebar-collapse ToggleButton whose label
  //    renders as the literal text "Yes" (verified live: one element with text
  //    exactly "Yes" before the dialog opens, two after). Clicking it collapses
  //    the sidebar, and that re-render DISMISSES the confirm dialog — which is
  //    precisely the observed end state (no dialog, row intact). pressButton
  //    now prefers non-toggle matches, but this step no longer needs that
  //    fallback at all: it scopes strictly to the dialog it just opened.
  //
  // Verified live that this exact sequence works and that the delete itself was
  // never the problem: clicking the dialog's own Yes fires
  // POST /admin/session-list-data-action -> 200 and the row disappears
  // immediately (dialog text is "Confirmation / Please confirm your choice /
  // Cancel / Yes"), reproduced on several different sessions.
  const deleteControl = row.locator(
    "button[title='Delete'], button[title='Supprimer'], a[title='Delete'], a[title='Supprimer'], .mdi-delete",
  )
  const dialog = page.locator(".p-confirmdialog, [role='alertdialog']")

  for (let attempt = 1; attempt <= 2; attempt++) {
    page.once("dialog", (nativeDialog) => nativeDialog.accept().catch(() => {}))
    await deleteControl.first().click()

    await dialog
      .first()
      .waitFor({ state: "visible", timeout: 10_000 })
      .catch(() => {})
    const accept = dialog.getByRole("button", { name: /^(Yes|Oui)$/i })
    if (await isSoonVisible(accept, 5_000)) {
      await accept.first().click()
    }
    // The table refetches after the delete, so give the row a real chance to
    // disappear before judging the attempt.
    await row
      .first()
      .waitFor({ state: "detached", timeout: 10_000 })
      .catch(() => {})
    if ((await row.count()) === 0) {
      break
    }
  }

  await expect(page.locator(".p-confirmdialog:visible")).toHaveCount(0)
  await expect(page.locator("body")).not.toContainText(sessionName)
})

// Mink's built-in "I follow" (MinkContext::iClickLink(), not custom
// FeatureContext code) clicks a link resolved by id, then title attribute,
// then visible text/label (e.g. an image link's alt text) — course.feature
// uses plain visible text throughout ("Course description", "Documents",
// etc.), so the text tier is what actually matters here, but the id/title
// tiers are kept for parity with Mink's own resolution order.
// Not ported — new, for toolAssessments.feature's subscribe scenario. The
// subscribe_user.php picker only lists users NOT already in the course, so
// "Then I should see Noa" / "I follow Register" hard-fails on a reused box
// where a previous run of this file already subscribed norizales (or a
// later scenario's teardown didn't run). Clicking Register when it's there,
// and treating its absence as "already subscribed", is the same outcome the
// rest of the file needs.
Then("I follow {string} if it is visible", async ({ page }, link: string) => {
  const candidates = [
    page.getByRole("link", { name: link, exact: true }),
    page.getByRole("button", { name: link, exact: true }),
    page.locator(`a:has-text("${link}")`),
  ]
  for (const locator of candidates) {
    if (await isSoonVisible(locator, 8000)) {
      await locator.first().click()
      return
    }
  }
})

When("I follow {string}", async ({ page }, link: string) => {
  await failIfLoginPage(page, `follow "${link}"`)
  await dismissBlockingUi(page)
  if (looksLikeIdentifier(link)) {
    const byId = page.locator(`#${link}:visible`)
    if (await byId.count()) {
      await byId.first().click()
      return
    }
  }
  // Real CI failure: questionPool.feature's course-tool toolbars (Vue
  // "Tests"/"Exercises" views) render their icon-only links a moment after
  // the page itself settles — not necessarily gated by any network request
  // Playwright can observe (client-side reactive state), so even a
  // preceding bounded "wait for the page content to settle" step doesn't
  // reliably cover it. This tier's own instant, non-retrying `.count()`
  // check could lose that race and fall through to the roleLink/exact-text
  // tiers below for a link that WOULD have matched a moment later — the
  // same brief-render-delay tolerance the roleLink tier right below
  // already gets via isSoonVisible(), just not applied here until now.
  //
  // Real CI failure (2nd occurrence, toolExerciseAdmin.feature's "Import
  // exercise to test questions categories"): the same toolbar's whole
  // container is gated behind ExerciseListView.vue's `canManage` ref, which
  // starts `false` and only flips after an async fetch resolves — confirmed
  // by reading the component directly. On a loaded/slow CI runner (this
  // failure's own run took 1.8h vs a prior run's 1.4h) that fetch can
  // outlast this tier's 2s isSoonVisible() window, so both this tier AND
  // roleLink below lose the race and execution falls through to the final
  // exact-text tier — which can NEVER match an icon-only button (no text
  // node, only a `title` attribute), turning a transient render delay into
  // a hard 90s timeout instead of a slightly slower click. Widened the
  // window on both of these two tiers to give that async gate real headroom
  // without weakening the final tier's semantics for links that genuinely
  // don't exist.
  const byTitle = page.locator(`a[title="${link}"]:visible`)
  if (await isSoonVisible(byTitle, 6000)) {
    await byTitle.first().click()
    return
  }
  const roleLinkExact = page.getByRole("link", { name: link, exact: true })
  if (await isSoonVisible(roleLinkExact, 6000)) {
    await clickFirstOrForce(roleLinkExact, page)
    return
  }
  // Non-exact last among role matches: "Exercise 1" would otherwise also
  // match "Exercise 1 - Copy" and click() the first of two, which is usually
  // the intended row — keep it only when an exact accessible name is absent.
  const roleLink = page.getByRole("link", { name: link })
  if (await isSoonVisible(roleLink, 3000)) {
    await clickFirstOrForce(roleLink, page)
    return
  }
  // Not in the original Mink cascade — new. toolWork.feature's Vue
  // assignment list renders its row title as a plain `<a>` with NO `href`
  // attribute at all (confirmed via a real DOM dump) — without an href, it
  // has no implicit "link" role, so getByRole("link") never matches it.
  // Falls back to a plain exact-text match, which works regardless of the
  // element's actual role/tag. Visible-only: a hidden sidebar label with the
  // same text sorts first in DOM order and is never actionable.
  await page.getByText(link, { exact: true }).filter({ visible: true }).first().click()
})

// Not ported — new, for toolUsers.feature. Real CI failure on a fresh,
// cold-cache install: "I follow 'Users'" on a course homepage fell all the
// way through to the plain exact-text tier above and clicked the
// Administration SIDEBAR's own "Users" PanelMenu entry instead of the
// course tool's own "Users" link — confirmed live both exist simultaneously
// on the same page (`getByText("Users", { exact: true })` matches 2:
// the sidebar's `<span class="p-panelmenu-item-label">` inside a collapsed
// submenu, genuinely never visible, and the course-tools list's own
// `<a class="course-tool__title">`, visible). The sidebar span sorts first
// in DOM order, so a bare `.first().click()` hangs the whole test timeout
// waiting for an element that will never become visible on its own.
// The byTitle/roleLink tiers above don't save this case either: the
// sidebar item is an `<a>` with no `href` (so it doesn't qualify for
// getByRole("link")) and neither element has a `title` attribute — and on
// a slow/cold box the course-tools list's own client-side render (a
// separate async fetch) can still lose the race against those two tiers'
// combined timeout budget, which is exactly what made this reproduce in CI
// but not on a warmed-up local dev box. Scoping directly to the
// course-tools list's own link class sidesteps the ambiguity entirely
// instead of racing it.
When("I follow the course tool {string}", async ({ page }, toolName: string) => {
  await page
    .locator("a.course-tool__title")
    .filter({ hasText: new RegExp(`^\\s*${escapeRegExp(toolName)}\\s*$`) })
    .first()
    .click()
})

// Ported from FeatureContext::confirmPopup(). Native `confirm()` dialogs are
// already handled by the listener "I click the ... element" attaches above —
// by the time this step runs any such dialog is already gone, so this is a
// no-op for career.feature's own scenarios. Kept as a real fallback (not
// deleted) for the SweetAlert2 (.swal2-container) case Behat's original step
// also handled, for whichever future ported feature uses that instead.
When(/^(?:|I )confirm the popup$/, async ({ page }) => {
  const modal = page.locator(".swal2-container")
  if (await modal.count()) {
    await modal.locator(".swal2-confirm").click()
  }
})

// Ported from FeatureContext::iHaveAFriend(). Establishes a real, accepted
// friend relationship between the fixed admin account and an arbitrary user,
// entirely via the same two legacy AJAX endpoints the original Behat step
// shelled out to (GET requests, matching Mink's plain visit() semantics) —
// admin sends the invitation, then the target user's own session accepts it.
// Ends logged back in as admin, matching the original's own final
// iAmAPlatformAdministrator() call, since the next Gherkin step generally
// assumes an admin session is still current.
//
// Unlike the original PHP (which re-logs-in as admin as its own first action,
// redundantly — both socialGroup.feature scenarios using this step already
// have "Given I am a platform administrator" immediately before it), this
// does NOT repeat that login: the Vue /login route redirects straight to the
// dashboard when a session cookie is already active (confirmed directly —
// navigating there mid-admin-session lands on the Home page, never rendering
// #login), so a redundant loginAs("admin") right after one that already
// happened hangs forever waiting for a login form that will never appear.
// Mink's Selenium session apparently tolerated the original's redundant call
// (or a subtly different /login behavior in the legacy stack did); this
// doesn't, so the fix is to simply not repeat it.
// friendId used to be a hardcoded literal passed in from the Gherkin step
// ("with id \"11\"", later "with id \"10\""), assuming a fixed seed order —
// disproven TWICE by real CI runs (fbaggins landed at different ids across
// runs depending on exactly what else seeded first). Looked up dynamically
// instead via message.ajax.php's own working "find_users" action (the same
// endpoint the real "New message" recipient search box uses), which resolves
// a username to its real id regardless of what that id happens to be this run.
let lastFriendUserId: string | null = null

Given("I have a friend named {string}", async ({ page }, friendUsername: string) => {
  const searchResponse = await page.request.get(
    `/main/inc/ajax/message.ajax.php?a=find_users&q=${encodeURIComponent(friendUsername)}&page_limit=10`,
  )
  const { items } = await searchResponse.json()
  const match = items?.[0]
  if (!match) {
    throw new Error(`find_users returned no match for username "${friendUsername}"`)
  }
  const friendId = String(match.id)
  lastFriendUserId = friendId
  // Resolve admin's id WHILE still authenticated as admin. /api/users is
  // not listable as a student (fbaggins), which is who we switch to next
  // to accept the invitation — a first version of this lookup ran after
  // loginAs(friendUsername) and got an empty hydra:member.
  const adminLookup = await page.request.get("/api/users?username=admin", {
    headers: { Accept: "application/ld+json" },
  })
  const { "hydra:member": adminMembers } = await adminLookup.json()
  const adminId = adminMembers?.[0]?.id
  if (!adminId) {
    throw new Error("Could not resolve the admin user's id")
  }
  // SocialController::user() only accepts "add_friend" for an invitation that is pending, and only lets
  // the invitee accept it. The invitation itself has to come from the friend: an admin or teacher inviting
  // a student is refused unless social.social_make_teachers_friend_all is on. So the friend invites admin
  // and admin accepts. In-page fetch (not page.request.post): CsrfProtectionListener needs the
  // Origin/Referer/Sec-Fetch-Site of a same-origin browser request.
  const userAction = (targetUserId: number, action: string) =>
    page.evaluate(
      async ({ targetUserId, action }) => {
        const response = await fetch("/social-network/user-action", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            targetUserId,
            action,
            subject: "Add me",
            content: "Add me",
            is_my_friend: true,
          }),
        })
        return { status: response.status, body: await response.text() }
      },
      { targetUserId, action },
    )
  const assertSuccess = (result: { status: number; body: string }, action: string) => {
    if (result.status >= 400 || !result.body.includes("success")) {
      throw new Error(`${action} failed with ${result.status}: ${result.body}`)
    }
  }

  // An explicit /logout before switching user is needed: this page already carries the admin cookie.
  await page.goto("/logout")
  await loginAs(page, friendUsername)
  const invitation = await userAction(Number(adminId), "send_invitation")
  // The suite does not delete the friendship afterwards, so on a database that already ran this step the
  // two are friends (or invited) already: nothing is left to do, and that is what the step promises.
  const alreadyRelated = invitation.body.includes("already exists")
  if (!alreadyRelated) {
    assertSuccess(invitation, "send_invitation")
  }
  await page.goto("/logout")
  await loginAs(page, "admin")
  if (!alreadyRelated) {
    assertSuccess(await userAction(Number(friendId), "add_friend"), "add_friend")
  }
})

// Not ported — new, for specialCase2TutorWorkflow.feature's "assign a learner to a student's superior" action.
// Calls the endpoints of the "Student's superior follow up" report (/reporting/admin/student-bosses) instead of its
// page: the superiors are paginated, and studentBossReport.feature already covers the page itself.
When(
  "I assign the learner {string} to the student's superior {string}",
  async ({ page }, learnerUsername: string, bossUsername: string) => {
    const headers = { Accept: "application/json", "Sec-Fetch-Site": "same-origin" }
    const bosses = await page.request.get(
      `/main/inc/ajax/message.ajax.php?a=find_users&q=${encodeURIComponent(bossUsername)}&page_limit=10`,
    )
    const bossId = (await bosses.json()).items?.[0]?.id
    if (!bossId) {
      throw new Error(`find_users returned no match for username "${bossUsername}"`)
    }
    const learners = await page.request.get(
      `/global-reporting/student-bosses/learners-data?q=${encodeURIComponent(learnerUsername)}`,
      { headers },
    )
    const found: { id: number; label: string }[] = await learners.json()
    if (found.length !== 1) {
      throw new Error(
        `Expected one learner matching "${learnerUsername}", found ${found.length}. Verify that self-registration completed and the account has the student role.`,
      )
    }
    const assigned = await page.request.post(`/global-reporting/student-bosses/${bossId}/learners`, {
      headers,
      data: { learnerId: found[0].id },
    })
    expect(assigned.ok(), `Cannot assign "${learnerUsername}" to "${bossUsername}"`).toBeTruthy()
  },
)

// Not ported — new, for specialCase2TutorWorkflow.feature. Several legacy
// pages a tutor navigates to (the learner report, the "send legal agreement"
// action, the diagnostic-finalization message link) are only reachable with
// the LEARNER's real numeric id in the URL/query string — never "67" or any
// other literal, which is only ever true by coincidence of one specific
// historical seed run (same reasoning as lastFriendUserId elsewhere in this
// file). Resolved once via find_users and remembered module-scoped, then
// substituted for a "USER_ID" placeholder in the path.
let lastResolvedUserId: string | null = null

// find_users only returns every user to an administrator (or when the platform allows sending messages to all users):
// anyone else finds their friends only. A tutor looking up a learner would therefore find nobody, so an id resolved once
// (while an administrator is logged in) is remembered by username and reused by every later lookup of that username.
// Playwright starts a new worker process after a failed test, which loses module state: the ids are therefore also
// persisted in a small JSON file, used only as a fallback when find_users returns nothing.
const resolvedUserIdsFile = path.join(os.tmpdir(), "chamilo-playwright-resolved-user-ids.json")
const resolvedUserIds = new Map<string, string>()

function readPersistedUserIds(): Record<string, string> {
  try {
    return JSON.parse(fs.readFileSync(resolvedUserIdsFile, "utf8"))
  } catch {
    return {}
  }
}

function persistUserId(username: string, id: string): void {
  try {
    fs.writeFileSync(resolvedUserIdsFile, JSON.stringify({ ...readPersistedUserIds(), [username]: id }))
  } catch {
    // best effort: the in-memory cache still works
  }
}

async function findUserIdByUsername(page: Page, username: string): Promise<string> {
  const cached = resolvedUserIds.get(username)
  if (cached) {
    return cached
  }
  const response = await page.request.get(
    `/main/inc/ajax/message.ajax.php?a=find_users&q=${encodeURIComponent(username)}&page_limit=10`,
  )
  const { items } = await response.json()
  const id = items?.[0]?.id
  if (!id) {
    const persisted = readPersistedUserIds()[username]
    if (persisted) {
      resolvedUserIds.set(username, persisted)

      return persisted
    }
    throw new Error(
      `find_users returned no match for username "${username}" (it only lists friends to a non-administrator: ` +
        "resolve the id while an administrator is logged in)",
    )
  }
  resolvedUserIds.set(username, String(id))
  persistUserId(username, String(id))

  return String(id)
}

When(
  "I open compose with repeated recipients {string} and {string}",
  async ({ page }, first: string, second: string) => {
    const firstId = await findUserIdByUsername(page, first)
    const secondId = await findUserIdByUsername(page, second)
    const names = await page.evaluate(
      async (ids) => {
        return Promise.all(
          ids.map(async (id) => {
            const response = await fetch(`/api/users/${id}`, { headers: { Accept: "application/ld+json" } })
            if (!response.ok) throw new Error(`Unable to load user ${id}`)
            const user = await response.json()
            return user.fullName || user.username
          }),
        )
      },
      [firstId, secondId],
    )
    await gotoReliably(page, `/resources/messages/new?send_to_users=${firstId},${secondId},${firstId}`)
    const recipients = page.locator(".field").filter({ has: page.locator("#to") })
    for (const name of names) {
      await expect(recipients.getByText(name, { exact: true })).toHaveCount(1)
    }
  },
)

When("I resolve the user id for {string}", async ({ page }, username: string) => {
  lastResolvedUserId = await findUserIdByUsername(page, username)
})

Given("I am on {string} with the resolved user id", async ({ page }, pathTemplate: string) => {
  if (!lastResolvedUserId) {
    throw new Error('No user id resolved — run "I resolve the user id for ..." right before this.')
  }
  await gotoReliably(page, pathTemplate.replace("USER_ID", lastResolvedUserId))
})

// Not ported — new, for the PDF exports of the learner report. Unlike
// every other address opened via the step above, these ones never
// return a page — it's a real file download, confirmed live: page.goto()
// on this URL throws "Download is starting" (Playwright cancels the
// navigation itself in favor of the download), which "I am on ... with the
// resolved user id" has no way to tolerate. Racing page.goto() against
// waitForEvent("download") and treating that specific error as the expected
// outcome — rather than a real failure — lets the scenario assert the
// action succeeded (a download actually started) without saving the file
// anywhere; the file's own content isn't what this scenario checks.
When("I trigger the download at {string} with the resolved user id", async ({ page }, pathTemplate: string) => {
  if (!lastResolvedUserId) {
    throw new Error('No user id resolved — run "I resolve the user id for ..." right before this.')
  }
  const url = pathTemplate.replace("USER_ID", lastResolvedUserId)
  const [download] = await Promise.all([
    page.waitForEvent("download"),
    page.goto(url).catch((error) => {
      if (!String(error).includes("Download is starting")) {
        throw error
      }
    }),
  ])
  await download.cancel()
})

// New, for the certificate of the learner report: the Vue button asks the server for the file and then saves it.
When("I download a file by clicking the {string} element", async ({ page }, selector: string) => {
  const [download] = await Promise.all([page.waitForEvent("download"), page.locator(selector).click()])
  await download.cancel()
})

// Not ported — new, for specialCase2TutorWorkflow.feature's "assigned
// sessions" panel (load_search.php's own session-search jqGrid, reached
// with ?user_id=<id>&save=&_qf__load=). Doesn't click ".first()" N times
// the way the Behat source did ("i.mdi-plus" 5 times): confirmed live via
// the sessions API (session_rel_users) that each click DOES subscribe the
// learner, but the grid's own row rendering never flips that row's icon
// from "S'inscrire" (mdi-plus-box) to a delete icon on reload — a real,
// separately-reportable staleness bug in that grid, not something worth
// working around by re-deriving "the next available row" client-side.
// Collecting the first N *distinct* subscribe links up front and visiting
// each once sidesteps it entirely: it exercises the exact same
// subscribe_user action per session, just addressed directly.
When(
  "I subscribe the learner {string} to the first {int} available sessions",
  async ({ page }, learnerUsername: string, count: number) => {
    const learnerId = await findUserIdByUsername(page, learnerUsername)
    await gotoReliably(page, `/main/search/load_search.php?user_id=${learnerId}&save=&_qf__load=`)
    await page.waitForLoadState("networkidle")
    const hrefs = await page.evaluate(() =>
      Array.from(document.querySelectorAll('a[href*="action=subscribe_user"]'))
        .map((a) => a.getAttribute("href"))
        .filter((href): href is string => href !== null),
    )
    const uniqueHrefs = [...new Set(hrefs)].slice(0, count)
    if (uniqueHrefs.length < count) {
      throw new Error(
        `Found only ${uniqueHrefs.length} distinct "subscribe" links on load_search.php, needed ${count}.`,
      )
    }
    for (const href of uniqueHrefs) {
      await gotoReliably(page, href)
      await page.waitForLoadState("networkidle")
    }
  },
)

// Not ported — new, companion to the step above: the jqGrid staleness noted
// there means the UI itself cannot confirm the subscriptions took effect,
// so this reads the ground truth back from the API instead — the same
// SessionRelUser collection the "assigned sessions" panel is itself backed
// by.
Then(
  "the user {string} should be subscribed to at least {int} sessions",
  async ({ page }, username: string, minCount: number) => {
    const searchResponse = await page.request.get(
      `/main/inc/ajax/message.ajax.php?a=find_users&q=${encodeURIComponent(username)}&page_limit=10`,
    )
    const { items } = await searchResponse.json()
    const userId = items?.[0]?.id
    if (!userId) {
      throw new Error(`find_users returned no match for username "${username}"`)
    }
    const response = await page.request.get(`/api/session_rel_users?user=/api/users/${userId}`, {
      headers: { Accept: "application/ld+json" },
    })
    const data = await response.json()
    const total = data["hydra:totalItems"] ?? 0
    if (total < minCount) {
      throw new Error(
        `User "${username}" (id ${userId}) is subscribed to only ${total} session(s), expected >= ${minCount}.`,
      )
    }
  },
)

// Not ported — new. socialGroup.feature originally hardcoded the just-created
// group's id (assuming it's always "1", the first-ever usergroup row) — a
// real CI run disproved that: usergroup rows are shared with class.feature's
// classes (different group_type, same table/id sequence, different worker,
// no ordering guarantee), so another file can legitimately win id 1. Reads
// the real id off group_add.php's own success redirect instead
// (`social/group_view.php?id=<id>`, confirmed in its source) — module-level,
// not page-scoped, matching this file's existing settingsPage/
// settingsSnapshot pattern for state shared across scenarios in the same
// worker (fullyParallel:false keeps a file's scenarios sequential in one
// worker, so this is safe).
let lastCreatedGroupId: string | null = null

Then("I remember the created group id", async ({ page }) => {
  // Success path: group_add.php redirects to group_view.php?id=<id>.
  // Duplicate-title path: UserGroupModel::save() returns false when
  // usergroup_exists(title), and group_add.php then api_location()'s back
  // to itself — no id in the URL. That happens on a reused box that already
  // has "Behat Test Group" from a previous run of this file. Look the
  // existing group up from the groups list instead of failing; CI's fresh
  // install still takes the success-redirect path.
  const fromUrl = page.url().match(/[?&]id=(\d+)/)
  if (fromUrl) {
    lastCreatedGroupId = fromUrl[1]
    return
  }
  await gotoReliably(page, "/main/social/groups.php")
  const myGroupsTab = page.getByRole("tab", { name: "My groups" })
  if (await myGroupsTab.count()) {
    await myGroupsTab.click()
  }
  // groups.php cards put the group title in an image overlay, not in the
  // <a> text (the link's accessible name is empty; confirmed via a real
  // snapshot: heading+link to group_view.php?id=2 with no text). Match by
  // href, scoped to this user's groups tab.
  const link = page.locator('a[href*="group_view.php?id="]').first()
  // The card's title is an image overlay; the <a href="group_view.php?id=N">
  // is present but CSS-hidden (Playwright: "34 × locator resolved to hidden").
  // We only need the id from the href, not a click.
  await link.waitFor({ state: "attached", timeout: 15_000 })
  const href = (await link.getAttribute("href")) || ""
  const fromList = href.match(/[?&]id=(\d+)/)
  if (!fromList) {
    throw new Error(`Could not find a group id in the current URL (${page.url()}) or on the groups list`)
  }
  lastCreatedGroupId = fromList[1]
})

// Ported from FeatureContext::iInviteAFriendToASocialGroup(), but the
// original's own assumption about this field was wrong (confirmed by
// actually reading the rendered HTML, not just the PHP source):
// FormValidator::addMultiSelect('invitation', ...) does NOT render a single
// plain <select multiple name="invitation[]"> — it renders a dual-listbox
// widget (jQuery "multiselect" plugin, initialized by an inline <script>):
// a LEFT <select id="invitation" name="invitation-f[]"> holding every
// available friend as a real <option>, and a RIGHT <select id="invitation_to"
// name="invitation[]"> — the one actually submitted — which starts EMPTY and
// only gets populated when the widget's own JS moves an option over (via the
// #invitation_rightSelected button, or a double-click). Directly calling
// selectOption() on name="invitation[]" (the right side) can never work: it
// has no options to select until this step runs. Mink's original fillField()
// on the same target likely had the identical problem — plausibly another
// case (like the DataTable .rows() bug elsewhere in this suite) where the
// original Behat step never actually worked either, just never got caught.
// Fixed by moving the friend's real <option> node from the left list to the
// right one directly (same "shell out to the DOM" approach already used
// elsewhere in this file for other JS-widget quirks, e.g. the Select2 steps
// above) rather than relying on the multiselect plugin's own click handler —
// clicking #invitation_rightSelected directly did not reliably move the
// option in practice (its init script may not always be attached in time);
// moving the actual <option> element and firing 'change' produces the exact
// same DOM state the plugin's own handler would, which is all the
// subsequent form submit cares about.
When("I invite the friend to the social group I just created", async ({ page }) => {
  if (!lastCreatedGroupId) {
    throw new Error('No group id remembered — run "I remember the created group id" right after creating it first.')
  }
  if (!lastFriendUserId) {
    throw new Error('No friend id remembered — run "I have a friend named ..." first.')
  }
  // gotoReliably, not a bare page.goto(): the preceding "I have a friend named
  // ..." step ends with loginAs(page, "admin"), whose SPA login finishes with a
  // client-side redirect. When that redirect is still in flight this goto is
  // cancelled by it, and Playwright reports the collision as a bare
  // `net::ERR_ABORTED` / "maybe frame was detached?" with no interrupting URL
  // to name — already in gotoReliably's retry set (isRetryableNavigationRace).
  await gotoReliably(page, `/main/social/group_invitation.php?id=${encodeURIComponent(lastCreatedGroupId)}`)
  const alreadyInvited = page.getByText("Users already invited")
  try {
    await page.waitForSelector("#invitation option", { timeout: 15_000 })
  } catch {
    // Reused box: this group already has the friend pending, so the
    // available list is empty and the "Users already invited" panel is
    // the durable success signal the scenario asserts next.
    if (
      await alreadyInvited
        .first()
        .isVisible()
        .catch(() => false)
    ) {
      return
    }
    const bodyText = ((await page.locator("body").textContent()) || "").replace(/\s+/g, " ").trim()
    throw new Error(
      `Available-friends list never populated for group ${lastCreatedGroupId} / friend ${lastFriendUserId}. Page text: ${bodyText.slice(0, 500)}`,
    )
  }
  await page.evaluate((value) => {
    const left = document.querySelector("#invitation") as HTMLSelectElement
    const right = document.querySelector("#invitation_to") as HTMLSelectElement
    const option = Array.from(left.options).find((o) => o.value === value)
    if (!option) {
      throw new Error(`No option with value "${value}" found in the available-friends list`)
    }
    option.selected = true
    right.appendChild(option)
    right.dispatchEvent(new Event("change", { bubbles: true }))
  }, lastFriendUserId)
  await pressButton(page, "submit")
})

Then("I should see {string}", async ({ page }, text: string) => {
  // `.filter({ visible: true })` before `.first()`, so this picks the first
  // VISIBLE match rather than the first match in DOM order.
  //
  // getByText() matches by case-insensitive SUBSTRING, which makes short or
  // common assertion strings collide with unrelated content — and if the
  // colliding element happens to be hidden, the assertion fails with a
  // baffling `unexpected value "hidden"` about an element nobody was looking
  // for. Real instance: admin/fileIntegrity.feature asserted "Actions" (a
  // column header) and resolved instead to a hidden <li> in a collapsed
  // file-report list, because
  // "tests/CoreBundle/.../TrainingSatisfactionSurveyCreatorTest.php" contains
  // "...Satisfaction'S'urvey..." -> "actionsurvey" -> "actions".
  //
  // Substring matching is deliberately KEPT rather than switched to
  // { exact: true }: most callers assert a name or phrase nested inside a
  // larger element (a table row, a toast, a heading), so exact matching would
  // break a great many currently-correct assertions. Filtering to visible
  // fixes the actual failure mode — picking an element the user cannot see —
  // without changing what counts as a match. Strictly more permissive than
  // before for passing cases; it can only change the outcome where the old
  // code would have chosen a hidden element and failed.
  //
  // Note this does NOT rescue a genuinely ambiguous VISIBLE match (the
  // "TEMP" matching the word "template" trap documented in course.feature).
  // For short strings, prefer asserting something distinctive.
  await expect(page.getByText(text).filter({ visible: true }).first()).toBeVisible()
})

Then("I should see the current access URL", async ({ page }) => {
  await expect(page.getByText(currentSiteAccessUrl()).first()).toBeVisible()
})

// Not ported — new. The installer always inserts access_url.id=1 as
// http://localhost/ (see actionInstall.feature browsing CI's localhost
// vhost). The admin UI at /admin/urls/manage is how that row gets changed
// to the site's real public URL afterwards. adminMultiUrls.feature asserts
// the displayed URL, so this has to run first in that file (and is
// idempotent if the row is already correct).
When("I set the default access URL to the current site URL", async ({ page }) => {
  const target = currentSiteAccessUrl()
  await gotoReliably(page, "/admin/urls/manage")
  await expect(page.getByText("Multiple access URL").first()).toBeVisible()
  await pressButton(page, "Edit")
  await fillReliably(await resolveField(page, "access-url-url"), target)
  await pressButton(page, "Save")
  await expect(page.getByText(target).first()).toBeVisible()
})

// URL assertions — used when a success path is a redirect (e.g. extra_fields.php
// leaves action=add only on validation failure; on save it Location-redirects
// to the list). More reliable than flash toasts for legacy header()+exit flows
// where the Symfony flash bag does not always survive into the next request's
// #app[data-flashes] payload. Use expect().toHaveURL (auto-retrying), never a
// one-shot page.url() read — form submit is POST-redirect-GET and a plain
// url() snapshot can still see the pre-redirect address.
Then("the URL should contain {string}", async ({ page }, part: string) => {
  await expect(page).toHaveURL(new RegExp(part.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")))
})

Then("the URL should not contain {string}", async ({ page }, part: string) => {
  // Negative URL match: poll until the forbidden substring is gone (or timeout).
  await expect.poll(() => page.url(), { timeout: 15_000 }).not.toContain(part)
})

// Pathname-only deny check. Needed because a Vue-router access deny can land
// on /login?redirect=/admin/system-status... — the full URL still CONTAINS
// that path as a query value, so "the URL should not contain" would false-
// fail a genuine redirect-to-login. Polls until the Vue guard (or a Symfony
// 302) has actually left the protected path.
Then("the page path should not start with {string}", async ({ page }, prefix: string) => {
  await expect
    .poll(() => new URL(page.url()).pathname, { timeout: 15_000 })
    .not.toMatch(new RegExp(`^${prefix.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}(?:/|$)`))
})

// Used for the CidReqListener access-denied redirect chain (AccessDeniedHttpException
// -> ExceptionListener flashes + redirects to the `index` route, "/"). A plain
// "the URL should contain '/'" is unusable here since every URL's path starts
// with "/" — this asserts the path component is genuinely empty (root), not a
// substring match.
Then("the URL should be the site root", async ({ page }) => {
  await expect(page).toHaveURL(/^https?:\/\/[^/]+\/(?:\?.*)?$/)
})

// Mirrors Mink's assertPageNotContainsText: checks the page's raw text, not
// a specific element's visibility, since there's nothing to select when the
// text is genuinely absent (career.feature's delete scenario: confirms
// "Developer Copy" then "Developer" are both gone after each delete).
Then("I should not see {string}", async ({ page }, text: string) => {
  await expect(page.locator("body")).not.toContainText(text)
})

When("I wait until I no longer see {string}", async ({ page }, text: string) => {
  await expect(page.locator("body")).not.toContainText(text, { timeout: 30_000 })
})

// FeatureContext::waitForThePageToBeLoaded() / waitVeryLongForThePageToBeLoaded()
// / waitForThePageToBeLoadedWhenReady() / waitOneMinuteForThePageToBeLoaded()
// all use hardcoded sleeps (8s / 14s / 9s / 60s) because Mink/Selenium has no
// reliable auto-wait. Playwright's actions and assertions already auto-wait/
// retry, so these are kept only to match ported scenarios 1:1 rather than as
// blind sleeps — including "wait one minute", used by actionInstall.feature
// right after the final install button, where the real wait is however long
// schema creation actually takes: the subsequent "I should see" step's own
// polling (up to the test timeout) covers that, not this step itself. A real
// migration would likely delete all four and lean on Playwright's waiting.
//
// Behat's own regexes for these four allow an optional "I " prefix
// (`^(?:|I )wait ...$`), and actionInstall.feature genuinely uses both forms
// interchangeably (e.g. "Then wait for the page to be loaded" vs "And I wait
// for the page to be loaded") — so these are registered as regexes matching
// that same optional prefix, rather than as plain Cucumber-expression
// strings that would only match one exact form.
Then(/^(?:|I )wait for the page to be loaded$/, async ({ page }) => {
  await page.waitForLoadState("domcontentloaded")
})

Then(/^(?:|I )wait very long for the page to be loaded$/, async ({ page }) => {
  await page.waitForLoadState("domcontentloaded")
})

Then(/^(?:|I )wait for the page to be loaded when ready$/, async ({ page }) => {
  await page.waitForLoadState("networkidle")
})

Then(/^(?:|I )wait one minute for the page to be loaded$/, async ({ page }) => {
  await page.waitForLoadState("networkidle")
})

// Not ported — new. Bounded middle ground between the two waits above: a
// plain domcontentloaded settles fast but can leave a full-page-reload SPA
// route's own async content-fetch still in flight when the very next
// assertion's own (finite) auto-retry window starts, while "when ready"
// (networkidle) can hang the ENTIRE test timeout on this app's persistent
// background polling (already documented). Real CI failure: toolGroup.
// feature's "Check fapple's access to group announcements" / "Check
// acostea's access to group announcements" (originally one combined
// scenario, later split — see that file's own header comment on the split)
// visit 5 group-scoped announcement URLs back-to-back per user via "I visit
// URL saved with name ..." (a full page.goto() reload each time,
// re-bootstrapping the whole Vue app from scratch, not a cheap SPA-internal
// transition) — the underlying API call itself was confirmed live to be
// fast and correct (~300ms, right error body) for the specific check that
// failed, so the gap was in the FRONTEND finishing its async fetch-and-render
// within the assertion's own window, not the backend. Catching networkidle's
// own timeout (rather than using its default, which is the FULL test
// timeout) gives real extra settling time when the network genuinely does
// go quiet soon, without the unbounded hang risk.
Then(/^(?:|I )wait for the page content to settle$/, async ({ page }) => {
  await page.waitForLoadState("domcontentloaded")
  await page.waitForLoadState("networkidle", { timeout: 10_000 }).catch(() => {})
})

// Ported from FeatureContext::iShouldNotSeeAnError(). Its own .alert-danger
// check explicitly tolerates one that exists but has `display:none;` in its
// style attribute — jqGrid (careers.php and other legacy jqGrid list pages)
// always renders an empty, permanently display:none .alert-danger error bar
// in the DOM regardless of whether an error ever occurred, only populating/
// showing it on an actual AJAX error. A blanket toHaveCount(0) is stricter
// than the original and false-positives on that always-present element;
// :visible mirrors the original's actual intent (fail only on one that's
// really shown).
Then("I should not see an error", async ({ page }) => {
  await expect(page.locator("body")).not.toContainText(/internal server error/i)
  await expect(page.locator(".alert-danger:visible")).toHaveCount(0)
  await expect(page.locator(".p-message-error, .p-toast-message-error, .p-message-severity-error")).toHaveCount(0)
})

// Mink's "the response status code should be ..." (MinkContext::
// assertResponseStatus()), for admin/fileIntegrity.feature's access-control
// scenario. Reads the response captured by the last "I am on ..." navigation
// (gotoReliably) rather than making its own request, matching the original's
// own semantics of asserting on the CURRENT page's response, not a fresh one.
Then("the response status code should be {int}", async ({}, statusCode: number) => {
  if (!lastNavigationResponse) {
    throw new Error(
      'No navigation response recorded yet — "the response status code should be ..." must follow an "I am on ..." step.',
    )
  }
  expect(lastNavigationResponse.status()).toBe(statusCode)
})

// Not ported — new, for admin/antivirusScans.feature. In production the ExceptionListener turns a denied BROWSER
// navigation (Accept: text/html) into a redirect to the home page, so "I am on ..." followed by "the response status
// code should be 403" reads the 200 of that page. A data endpoint is called by the SPA with a JSON Accept header, and
// that is the request that must be refused with the real 403: this step sends exactly that, with the session cookies of
// the logged-in user.
Then(
  "a JSON request to {string} should be answered with status {int}",
  async ({ page }, url: string, statusCode: number) => {
    const response = await page.request.get(url, { headers: { Accept: "application/json" }, maxRedirects: 0 })
    expect(response.status(), `GET ${url}`).toBe(statusCode)
  },
)

// Ported from FeatureContext::focus() (Mink's findField() id -> name -> label
// cascade, then .focus()). toolAgenda.feature needs this before filling
// "date_range": DateRangePicker.php binds a jQuery daterangepicker widget to
// a plain text input, and focusing first mirrors the original Behat step's
// intent (a real user would click/focus the field before the picker
// initializes its popup) — though the actual value-setting still goes
// through the existing "I fill in ... with ..." step, which is enough on
// its own since .fill() dispatches both input and change events and the
// widget's bound '#id'.on('change', ...) handler (populates the two hidden
// _start/_end fields the form actually submits) only cares about the latter.
When(/^(?:|I )focus "([^"]*)"$/, async ({ page }, field: string) => {
  await (await resolveField(page, field)).focus()
})

// Not ported — new, generalizes the dual-listbox "move option across" DOM
// manipulation already used for socialGroup.feature's group_invitation.php
// (FormValidator::addMultiSelect() widget: a left `#<name>` <select> holding
// every available option, a right `#<name>_to` <select> — the one actually
// submitted — empty until JS moves an option over). That earlier version
// matched by the option's numeric `value`, which requires knowing an id in
// advance; toolAnnouncement.feature's "Choose recipients" widget
// (CourseManager::addUserGroupMultiSelect(), same underlying widget, field
// name "users") only ever needs to select a user by their visible name
// ("John Doe"), so this matches by trimmed option text instead. Same
// left->right DOM move + 'change' event dispatch as the original, just a
// different match key — kept as a separate step rather than changing the
// group-invitation one, since that one's numeric-value matching is still
// correct for its own use and changing it isn't needed here.
When("I select {string} from the multiselect {string}", async ({ page }, optionText: string, fieldName: string) => {
  const leftSelector = `#${fieldName}`
  const rightSelector = `#${fieldName}_to`
  await page.waitForSelector(`${leftSelector} option`)
  await page.evaluate(
    ({ leftSelector, rightSelector, optionText, fieldName }) => {
      const left = document.querySelector(leftSelector) as HTMLSelectElement
      const right = document.querySelector(rightSelector) as HTMLSelectElement
      const option = Array.from(left.options).find((o) => o.text.trim() === optionText)
      if (!option) {
        throw new Error(
          `No option with text "${optionText}" found in the "${fieldName}" list. Available options: ` +
            Array.from(left.options)
              .map((o) => o.text.trim())
              .join(", "),
        )
      }
      option.selected = true
      right.appendChild(option)
      right.dispatchEvent(new Event("change", { bubbles: true }))
    },
    { leftSelector, rightSelector, optionText, fieldName },
  )
})

// Ported from FeatureContext::saveCurrentUrlWithName() / visitUrlSavedWithName().
// toolGroup.feature's cross-user access-check scenario creates several
// announcements as one user, captures each one's own URL across FIVE separate
// "Create an announcement ..." scenarios, then TWO LATER scenarios ("Check
// fapple's/acostea's access to group announcements") revisit those exact URLs
// under a different login.
//
// A plain module-level Map is NOT enough, despite that being the obvious first
// instinct — a real CI run proved it: "Create an announcement as acostea and
// send only to fapple" (a scenario between the saves and the visits) failed on
// its first attempt (the loginAs() session-settling race) and passed on retry,
// and BOTH later "Check ... access" scenarios then failed with "No URL was
// saved under the name ...", even though the saving scenarios had already
// passed earlier in this SAME file. Playwright Test discards the worker
// process after any failed attempt and runs the retry (and everything the
// runner schedules onto that worker afterwards) in a fresh one — module-level
// state, including this Map, does not survive that. It is a coincidence this
// hadn't surfaced before: it only bites when some OTHER scenario between the
// save and the visit fails-and-retries, which is exactly what happened here.
// Persisting to disk survives a worker restart; an in-memory Map does not.
const savedUrlsFile = path.join(repoRoot, "var/test-results/playwright/saved-urls.json")

function readSavedUrls(): Record<string, string> {
  try {
    return JSON.parse(fs.readFileSync(savedUrlsFile, "utf-8"))
  } catch {
    return {}
  }
}

Then("I save current URL with name {string}", async ({ page }, name: string) => {
  const urls = readSavedUrls()
  urls[name] = page.url()
  fs.mkdirSync(path.dirname(savedUrlsFile), { recursive: true })
  fs.writeFileSync(savedUrlsFile, JSON.stringify(urls))
})

Then("I visit URL saved with name {string}", async ({ page }, name: string) => {
  const url = readSavedUrls()[name]
  if (!url) {
    throw new Error(`No URL was saved under the name "${name}"`)
  }
  await gotoReliably(page, url)
})

// Ported from FeatureContext::iMoveBackwardOnePage() (Mink's back() call).
Then("I move backward one page", async ({ page }) => {
  await page.goBack()
})

// Not ported — new, for toolGroup.feature's persistence checks after a
// settings save that shows no flash message at all (see common.steps.ts's
// other "no flash appears" notes for this feature) — re-opening the same
// form and reading a plain field's real value back is the only way left to
// confirm a save actually took effect.
Then("the field {string} should have value {string}", async ({ page }, field: string, value: string) => {
  await expect(await resolveField(page, field)).toHaveValue(value)
})

// Not ported — new, for toolExerciseAccessConditions.feature: the JSON of the access
// conditions is multi-line and pretty-printed, so only a part of it is asserted.
Then("the field {string} should contain {string}", async ({ page }, field: string, value: string) => {
  const escaped = value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")
  await expect(await resolveField(page, field)).toHaveValue(new RegExp(escaped))
})

// Not ported — new, for actionUserLogin.feature: PrimeVue sets aria-invalid with the error style.
Then(/^the field "([^"]*)" should( not)? be marked as invalid$/, async ({ page }, field: string, negated?: string) => {
  const input = await resolveField(page, field)
  if (negated) {
    await expect(input).not.toHaveAttribute("aria-invalid", "true")
  } else {
    await expect(input).toHaveAttribute("aria-invalid", "true")
  }
})

// Not ported — new, for toolExerciseAccessConditions.feature: a field frozen while another
// one is edited. Covers both disabled and read-only fields.
Then(/^the field "([^"]*)" should( not)? be editable$/, async ({ page }, field: string, negated?: string) => {
  const locator = await resolveField(page, field)
  if (negated) {
    await expect(locator).not.toBeEditable()
  } else {
    await expect(locator).toBeEditable()
  }
})

// Not ported — new, companion to "I check the ... radio button with ...
// value" above, for the same reason as the step just above: confirming a
// radio-group save actually persisted, since this tool's own settings
// saves show no flash message.
Then(
  "the {string} radio button with {string} value should be checked",
  async ({ page }, name: string, value: string) => {
    await expect(page.locator(`input[type="radio"][name="${name}"][value="${value}"]`)).toBeChecked()
  },
)

// Not ported — new, for toolGroup.feature's Vue announcement recipients
// field (PrimeVue MultiSelect, id="multiSelect") — a checkbox-list dropdown
// replacing the legacy dual-listbox "choose_recipients"/"users" widget
// entirely for this form. Matches an option by its exact visible text
// (e.g. "Fiona Apple Maggart (fapple)"), same text-matching rationale as
// "I select ... from the multiselect ..." above.
// Scoped to the open overlay: with `display="chip"` an already-selected value also
// renders as a `p-chip-label` with the same exact text, so an unscoped getByText
// matches twice and fails on strict mode. Clicking inside the overlay toggles, so
// pressing an already-selected option deselects it.
When("I press the multiselect option {string} in {string}", async ({ page }, optionText: string, fieldId: string) => {
  const field = page.locator(`#${fieldId}`)
  await field.scrollIntoViewIfNeeded()
  // Click the PrimeVue MultiSelect's own wrapper (`.p-multiselect`), not the inner hidden/
  // filter `#<fieldId>` input directly. Real CI-reproducible failure while bootstrapping an
  // admin test account: on a "chip display" MultiSelect (`/admin/user-add`'s "roles" field,
  // `p-multiselect-display-chip`), the input renders as a narrow child that does not reliably
  // bubble a click into PrimeVue's open-panel handler — `field.click({force:true})` on the
  // input alone left `.p-multiselect-overlay` never appearing (90s timeout), confirmed via a
  // bounding-box dump showing the input occupies only ~1/5 of the wrapper's clickable width.
  // Clicking the wrapper instead is safe for the plain "comma display" variant too (its click
  // still reaches the same PrimeVue handler either way) — it is a strict generalization, not a
  // field-specific special case.
  const trigger = field.locator(
    "xpath=ancestor-or-self::*[contains(concat(' ', normalize-space(@class), ' '), ' p-multiselect ')][1]",
  )
  await trigger.click({ force: true })
  const overlay = page.locator(".p-multiselect-overlay")
  await overlay.waitFor({ state: "visible" })
  await overlay.getByText(optionText, { exact: true }).click()
  await page.keyboard.press("Escape")
})

// Not ported — new, for toolLp.feature's "Prerequisites" field on a learning
// path's Settings page (LpForm.vue, `BaseSelect id="lp-prerequisite"`).
// NOT the same widget as the "I select ... from ..." step above: that step's
// own header comment documents PrimeVue's <Select> as a progressive
// enhancement over a real, CSS-hidden native <select> (true for the legacy
// /admin/settings/* pages, where selectOption() works directly) — but a
// BaseSelect rendered entirely by the Vue SPA has no such backing element at
// all. Confirmed live via the real failure: `#lp-prerequisite` resolved to
// `<span role="combobox" id="lp-prerequisite">`, and
// `locator.selectOption()` threw "Element is not a <select> element" outright
// rather than timing out. Same open-overlay-then-click-the-option shape as
// the multiselect step above, single-select PrimeVue `Select` instead of
// `MultiSelect` (`.p-select-overlay`/`[role="option"]`, confirmed live).
When("I select the dropdown option {string} in {string}", async ({ page }, optionText: string, fieldId: string) => {
  const field = page.locator(`#${fieldId}`)
  await field.scrollIntoViewIfNeeded()
  await field.click({ force: true })
  const overlay = page.locator(".p-select-overlay")
  await overlay.waitFor({ state: "visible" })
  await overlay.getByText(optionText, { exact: true }).click()
})

// Companion of the step above: a Vue-rendered PrimeVue `Select` has no <select> to read a value
// from, so check the label it shows. toHaveText retries, so it also waits for the form to load.
Then("the dropdown {string} should show {string}", async ({ page }, fieldId: string, optionText: string) => {
  await expect(page.locator(`#${fieldId}`)).toHaveText(new RegExp(`^\\s*${escapeRegExp(optionText)}\\s*$`))
})

// Not ported — new, for calendarCourseRecipients.feature. Variants of the two steps above
// for options whose full label depends on the install (a user's "Firstname Lastname
// (username)"), so they match a fragment such as "(admin)". The multiselect one closes the
// overlay by clicking the dialog title instead of pressing Escape: the calendar form is a
// PrimeVue Dialog, and Escape closes the whole dialog (confirmed live), not only the overlay.
When(
  "I press the multiselect option containing {string} in {string} inside the dialog",
  async ({ page }, optionText: string, fieldId: string) => {
    const trigger = page
      .locator(`#${fieldId}`)
      .locator("xpath=ancestor-or-self::*[contains(concat(' ', normalize-space(@class), ' '), ' p-multiselect ')][1]")
    // PrimeVue does not open the overlay while the options are loading.
    await expect(trigger.locator("[data-pc-section='loadingicon']")).toHaveCount(0, { timeout: 30_000 })
    await trigger.scrollIntoViewIfNeeded()
    await trigger.click()
    const overlay = page.locator(".p-multiselect-overlay")
    await overlay.waitFor({ state: "visible" })
    await overlay.getByRole("option").filter({ hasText: optionText }).first().click()
    await page.locator(".p-dialog-title:visible").first().click()
    await overlay.waitFor({ state: "hidden" })
  },
)

When(
  "I select the dropdown option containing {string} in {string}",
  async ({ page }, optionText: string, fieldId: string) => {
    const field = page.locator(`#${fieldId}`)
    const trigger = field.locator(
      "xpath=ancestor-or-self::*[contains(concat(' ', normalize-space(@class), ' '), ' p-select ')][1]",
    )
    await expect(trigger.locator("[data-pc-section='loadingicon']")).toHaveCount(0, { timeout: 30_000 })
    await trigger.scrollIntoViewIfNeeded()
    // The overlay of a previous select stays in the DOM while it fades out, and two overlays
    // break the strict locator below.
    const overlay = page.locator(".p-select-overlay")
    await expect(overlay).toHaveCount(0)
    await trigger.click()
    await overlay.waitFor({ state: "visible" })
    await overlay.getByRole("option").filter({ hasText: optionText }).first().click()
  },
)

// Not ported — new, for toolExerciseAdmin.feature. ExerciseQuestionSelectorView.vue's
// question-type picker (the icon grid on the "Add a question" page) renders each type as
// an icon-only <a> with NO visible text at all — a visually-hidden `sr-only` span carries
// the bare label, but both the real `title` AND `aria-label` attributes are set to the
// much longer `"{Label} - {help text}"` string (questionTypeTitle()) instead. That breaks
// both existing "I follow" tiers that could otherwise apply here: the exact-title tier
// needs the FULL string including the help text (which a Gherkin author shouldn't have to
// spell out and which differs per question type), and getByRole("link", { name }) computes
// its accessible name from that same long aria-label, not the sr-only text, so a plain
// label wouldn't exact-match either. Matches on the title attribute's own PREFIX instead —
// stable regardless of how long or how frequently-changed the trailing help text is.
When("I follow the question type {string}", async ({ page }, label: string) => {
  await page.locator(`a[title^="${label} - "]`).first().click()
})

// Not ported — new, for toolExerciseAdmin.feature's question-creation scenarios.
// ExerciseQuestionEditorView.vue's answer-table rows (Unique/Multiple answer, Exact
// selection, True-false variants, Global multiple answer, etc.) render each row's
// Answer/Comment TinyMCE editor with an id built from a per-row `localId` that embeds
// `Date.now()` (`exercise-answer-answer-${localId}` / `exercise-answer-comment-${localId}`,
// regenerated on every page load) — there is no fixed id "I fill in tinymce field ... with
// ..." could target for a specific row. `localId` itself always starts with the row's own
// zero-based index (`${index}-${timestamp}`), which IS stable, so this locates the row's
// real (random) editor id via that index prefix instead, then reuses the same
// set-content-and-fire-change approach as this file's other tinymce steps.
async function fillExerciseAnswerCell(page: Page, idPrefix: string, rowNumber: number, value: string) {
  const locator = page.locator(`textarea[id^="${idPrefix}${rowNumber - 1}-"]`)
  await locator.first().waitFor({ state: "attached" })
  const id = await locator.first().getAttribute("id")
  await waitForTinymceEditor(page, id as string, "filling a table-row editor")
  await page.evaluate(
    ({ id, value }) => {
      const editor = (window as any).tinymce.get(id)
      editor.setContent(value)
      editor.fire("change")
    },
    { id, value },
  )
}

When("I fill in the answer {int} text with {string}", async ({ page }, rowNumber: number, value: string) => {
  await fillExerciseAnswerCell(page, "exercise-answer-answer-", rowNumber, value)
})

When("I fill in the answer {int} comment with {string}", async ({ page }, rowNumber: number, value: string) => {
  await fillExerciseAnswerCell(page, "exercise-answer-comment-answer-", rowNumber, value)
})

// Not ported — new, companion to the two steps above. A row's own "correct" control is
// EITHER a single shared-name radio group with no per-row id at all (single-correct
// question types, e.g. Unique answer — every row's radio is literally
// `name="correct_answer"`) OR a per-row-indexed checkbox (multi-correct types, e.g.
// Multiple answer — `name="correct_answer_{index}"`), depending on the question type being
// created — tries the indexed checkbox first (only ever present for multi-correct types)
// and falls back to the Nth radio in the shared group otherwise.
When("I mark answer {int} as correct", async ({ page }, rowNumber: number) => {
  const indexed = page.locator(`input[name="correct_answer_${rowNumber - 1}"]`)
  if (await indexed.count()) {
    await indexed.check()
    return
  }
  await page
    .locator('input[name="correct_answer"]')
    .nth(rowNumber - 1)
    .check()
})

// Not ported — new, for the Matching question type's own "Match them" pair-answer
// editors — same randomized-id problem as the answer-table cells above
// (`exercise-matching-pair-${pair.localId}`, where `localId` is `pair-${timestamp}-
// {position}`), fixed the same way: locate the Nth pair's real editor id via DOM order
// (there are only ever two pair editors on this form) rather than a fixed id. Unlike the
// answer-table cells, the two MATCH OPTION editors ("A"/"B") are NOT randomized
// (`exercise-matching-option-option-1` / `-2`, confirmed live) and so need no equivalent
// step — the existing "I fill in tinymce field ... with ..." already works on those.
When("I fill in matching pair {int} with {string}", async ({ page }, pairNumber: number, value: string) => {
  const id = await page
    .locator('textarea[id^="exercise-matching-pair-pair-"]')
    .nth(pairNumber - 1)
    .getAttribute("id")
  if (!id) {
    throw new Error(`Could not find matching pair ${pairNumber}'s answer editor.`)
  }
  await waitForTinymceEditor(page, id as string, "filling a table-row editor")
  await page.evaluate(
    ({ id, value }) => {
      const editor = (window as any).tinymce.get(id)
      editor.setContent(value)
      editor.fire("change")
    },
    { id, value },
  )
})

// Not ported — new, for toolExerciseAdmin.feature's "Try exercise" scenario.
// ExercisePlayerView.vue's Matching question renders each pair's choice as a BaseSelect
// (PrimeVue Select, no native <select>) whose label is the same "Select" for every pair.
// Only one matching question is ever on screen at a time (one-question-per-page runtime),
// so targeting by DOM order (the Nth Select on the whole page) is unambiguous.
When("I select {string} from matching select {int}", async ({ page }, optionLabel: string, selectNumber: number) => {
  const trigger = page.locator(".p-select").nth(selectNumber - 1)
  await trigger.scrollIntoViewIfNeeded()
  await trigger.click()
  const overlay = page.locator(".p-select-overlay")
  await overlay.waitFor({ state: "visible" })
  await overlay.getByRole("option", { name: optionLabel, exact: true }).click()
  await overlay.waitFor({ state: "hidden" })
})

// Not ported — new, for the Fill in blanks question's runtime answer inputs. Their real
// name (`question_{questionId}_blank_{n}`) embeds the question's numeric id, only known at
// runtime — matches on the stable "_blank_{n}" SUFFIX instead of the full name.
When("I fill in blank {int} with {string}", async ({ page }, blankNumber: number, value: string) => {
  await page.locator(`input[name$="_blank_${blankNumber}"]`).fill(value)
})

// Not ported — new, for the Open question type's runtime answer field (ExercisePlayerView.vue), whose name or
// editor id is `question_{id}_text`, only known at runtime. It is a TinyMCE editor, except for a question that asks
// for a Scratch project URL, which stays a plain <textarea>. Only one is ever on screen (one-question-per-page).
When("I fill in the open answer with {string}", async ({ page }, value: string) => {
  const editorIdPattern = /^question_\d+_text$/
  const field = page
    .locator(
      'textarea[id^="question_"][id$="_text"]:not([id$="_oral_text"]), textarea[name^="question_"][name$="_text"]:not([name$="_annotation_text"])',
    )
    .first()
  await field.waitFor({ state: "attached" })
  const fieldId = (await field.getAttribute("id")) ?? ""

  if (!editorIdPattern.test(fieldId)) {
    await field.fill(value)

    return
  }

  await waitForTinymceEditor(page, fieldId, "filling the open answer")
  await page.evaluate(
    ({ id, content }) => {
      const editor = (window as any).tinymce.get(id)
      editor.setContent(content)
      editor.fire("change")
      editor.fire("input")
      editor.save()
    },
    { id: fieldId, content: value },
  )
})

// Not ported — new, for the True/False/Don't-know question types' runtime radios
// (Multiple answer true/false/don't know, Combination true/false/don't-know) — every row
// repeats the exact same three labels ("True"/"False"/"Don't know"), so a single
// getByLabel() is inherently ambiguous across rows; this checks EVERY row's matching
// option in one step, which is what both scenarios using it actually want (answer every
// row the same way).
//
// Real CI/local failure (toolExerciseAdmin.feature's "Try exercise", reproduced live):
// a `count()` snapshot taken right after "Next question" can still reflect the OUTGOING
// question's own row count — the SPA's question transition (unmount old question, mount
// the new one) doesn't always finish within "wait for the page content to settle"'s
// networkidle check, since the DOM swap can land a tick after the network itself goes
// quiet. Looping `.nth(i)` up to that stale, too-high count then targets an index that
// no longer exists once the real (smaller) question finishes mounting — Playwright
// retries forever ("element was detached from the DOM, retrying") since that index never
// reappears, hanging until the scenario times out with the new question's rows left
// entirely unanswered (confirmed via a real trace: "Combination true/false/don't-know",
// only 2 rows, snapshotted with NEITHER row checked, stuck retrying a 3rd match left over
// from the previous 4-row question). Waiting for the match count to be STABLE across two
// reads before looping avoids acting on that transient, too-high count.
When("I check every {string} option on the page", async ({ page }, label: string) => {
  const options = page.getByLabel(label, { exact: true })
  await options.first().waitFor({ state: "visible" })

  let count = await options.count()
  for (let attempt = 0; attempt < 10; attempt++) {
    await page.waitForTimeout(150)
    const recount = await options.count()
    if (recount === count) {
      break
    }
    count = recount
  }

  for (let i = 0; i < count; i++) {
    await options.nth(i).check()
  }
})

// Not ported — new, for toolExerciseAdmin.feature's "Try exercise" scenario. Waits for
// the NEXT question's own title <h2> to actually appear before returning, re-clicking
// "Next question" if it hasn't — defensive against ExercisePlayerView.vue's "Next
// question" button only being disabled while `isSavingAnswer` is true, which leaves a
// narrow window where a click could in principle land right as the previous save
// resolves and get swallowed. Kept as cheap insurance even though it turned out NOT to
// be the cause of this scenario's real scoring gap — see "I check the ... answer and let
// it register" below for what that actually was.
When('I press "Next question" until {string} appears', async ({ page }, nextTitle: string) => {
  const heading = page.locator("h2").filter({ hasText: new RegExp(`^\\s*${escapeRegExp(nextTitle)}\\s*$`) })
  const saving = page.getByRole("button", { name: "Saving", exact: true })
  const nextControl = page.locator("button:not([disabled]):not([aria-disabled='true'])").filter({
    hasText: /^\s*(Next question|Next page)\s*$/,
  })
  const deadline = Date.now() + 50_000
  while (Date.now() < deadline) {
    if (
      await heading
        .first()
        .isVisible()
        .catch(() => false)
    ) {
      return
    }
    if (await saving.isVisible().catch(() => false)) {
      await saving.waitFor({ state: "hidden", timeout: 20_000 }).catch(() => {})
      continue
    }
    if (await isSoonVisible(nextControl, 3_000)) {
      await nextControl.first().click()
    }
    if (await isSoonVisible(heading, 3_000)) {
      return
    }
  }
  await expect(heading.first()).toBeVisible()
})

When("I start the exercise", async ({ page }) => {
  await failIfLoginPage(page, "start the exercise")
  const startControl = page.locator("button:not([disabled]):not([aria-disabled='true'])").filter({
    hasText: /^\s*(Start test|Proceed with the test)\s*$/,
  })
  await expect(startControl.first()).toBeVisible({ timeout: 20_000 })
  await startControl.first().click()
})

// Not ported — new, for specialCase1Sessions.feature's session_add.php/session_edit.php
// date fields. These render as a flatpickr-style widget: a real `<input type="hidden"
// name="access_start_date">` carrying the "Y-m-d H:i" value actually submitted, paired
// with a separate visible text input the picker itself manages for display. Confirmed
// live: the hidden field already comes pre-filled with a sensible default (today's date/
// time) rather than empty, so a raw `.fill()` (which only works on visible, editable
// elements anyway — this is `type="hidden"`) was never an option here. Setting the DOM
// value directly and firing both `input` and `change` (mirroring `fillReliably()`'s own
// event pair elsewhere in this file) is enough for the FormValidator-rendered legacy page
// to pick up the new value on submit; no visual confirmation from the paired display
// input is needed since nothing here asserts against it.
When("I set hidden field {string} to {string}", async ({ page }, fieldName: string, value: string) => {
  await page.locator(`input[name="${fieldName}"]`).evaluate((el, value) => {
    ;(el as HTMLInputElement).value = value
    el.dispatchEvent(new Event("input", { bubbles: true }))
    el.dispatchEvent(new Event("change", { bubbles: true }))
  }, value)
})

// Not ported — new, for specialCase1Sessions.feature's session competency extra fields
// (extra_ecouter/extra_lire/etc. — CEFR-style "select your level" multi-selects). Every
// one of these FormValidator::addSelect()-rendered fields has a synthetic index-0
// "Please select an option" placeholder (confirmed live), so "select index 1" reliably
// picks the first REAL option regardless of how many meaningful options a given field
// has — same convention as course_add.php's own category/language selects, just without
// needing to know or spell out the option's actual (long, French) label text.
When("I select the first option from {string}", async ({ page }, fieldId: string) => {
  await page.locator(`#${fieldId}`).evaluate((el) => {
    const select = el as HTMLSelectElement
    select.selectedIndex = select.options.length > 1 ? 1 : 0
    select.dispatchEvent(new Event("change", { bubbles: true }))
  })
})

// Not ported — new, for specialCase1Sessions.feature's Learning Path builder. The
// resource panel (right-hand side of ExerciseLpBuilderView.vue-style pages, listing the
// course's own documents/exercises/etc. available to add) renders each item as a plain
// `<button>` with its exact title as text, inside a container confirmed live to be the
// ONLY element on the page matching this exact class combination
// (`div.divide-y.divide-gray-20.rounded-lg.border.border-gray-20.bg-white`) — scoping to
// it avoids also matching the SAME item's name once it's been added to the LP tree on the
// left (a real ambiguity: both panels can show an identically-labelled button at once).
// A single click (no drag-and-drop simulation needed) adds the item to the tree,
// confirmed live via the "Ajouté"/"Added" toast.
When("I add LP item {string} from the resource panel", async ({ page }, itemName: string) => {
  await page
    .locator("div.divide-y.divide-gray-20.rounded-lg.border.border-gray-20.bg-white")
    .getByRole("button", { name: itemName, exact: true })
    .click()
})

// Not ported — new, companion to the step above. The LP builder's resource panel shows
// one resource TYPE at a time (Documents/Tests/Links/Assignments/Forums/...), switched via
// a row of icon-only toolbar buttons whose `title` attribute is the (locale-dependent)
// type name — confirmed live both in English ("Tests") and French ("Exercices") courses.
// Needed before "I add LP item ... from the resource panel" for any item that isn't a
// plain document (the panel defaults to the Documents type on first load).
// Scoped to the builder's own tool buttons (LpBuilder.vue, `.lp-builder-tool-button`): the
// course tool bar above it holds a "Tests" icon with the same title, which a page-wide
// `[title="Tests"]` clicked instead, leaving the builder for the course's test list.
When("I switch the LP resource panel to {string}", async ({ page }, resourceType: string) => {
  await page.locator(`.lp-builder-tool-button[title="${resourceType}"]`).click()
})

// Not ported — new, for lpQuizAttemptHistory.feature. The learning path runtime shows the
// current item in an iframe (LpRuntime.vue, `iframe.lp-runtime-iframe`). Loading that
// iframe's URL as the page itself keeps every learning path parameter it carries
// (learnpath_id, learnpath_item_id, ...), so the item behaves exactly as inside the
// runtime, while every existing page-level step works on it.
When("I open the current learning path item in the page", async ({ page }) => {
  const frame = page.locator("iframe.lp-runtime-iframe")
  await expect(frame).toHaveAttribute("src", /.+/, { timeout: 30_000 })
  await gotoReliably(page, String(await frame.getAttribute("src")))
})

// Not ported — new, for specialCase1Sessions.feature's "final" document prerequisite
// (must complete the "Open question exercise" first, minimum score 0). Each LP tree item
// has its own "Prerequisites" icon (confirmed live via a real accessibility snapshot,
// title="Prerequisites") opening an inline panel below with one radio per EARLIER item in
// the LP (an item can only require something that precedes it — confirmed live: a later
// sibling never appears as an option), plus a Minimum/Maximum score pair that only
// applies — and only renders — for a prerequisite item that actually carries a score
// (an exercise), not a plain document. The minimum/maximum inputs' ids embed the
// prerequisite item's own numeric id (`lp-prerequisite-min-<id>`/`-max-<id>`, confirmed
// live), extracted here from the just-checked radio's own id
// (`lp-prerequisite-<id>`) rather than hardcoded, since that id is only known at runtime.
When(
  "I set the prerequisite of LP item {string} to {string} with minimum score {string}",
  async ({ page }, targetItem: string, sourceItem: string, minimumScore: string) => {
    // specialCase1 switches the interface language to French mid-file.
    // BaseButton only-icon uses the translated label as `title`/`aria-label`
    // ("Pré-requis" / "Modifier les prérequis"), so an English-only title
    // selector hung the full 15-minute budget with the French button visible.
    await page
      .locator(".rounded-lg.border.px-2.py-2", { hasText: targetItem })
      .locator('[title="Prerequisites"], [title="Pré-requis"], [aria-label="Prerequisites"], [aria-label="Pré-requis"]')
      .first()
      .click()
    const radio = page.getByRole("radio", { name: sourceItem, exact: true })
    await radio.check()
    const radioId = await radio.getAttribute("id")
    const numericId = radioId?.replace("lp-prerequisite-", "")
    const minimumInput = page.locator(`#lp-prerequisite-min-${numericId}`)
    if (await minimumInput.count()) {
      await minimumInput.fill(minimumScore)
    }
    await page.getByRole("button", { name: /Save prerequisites settings|Modifier les prérequis/i }).click()
  },
)
// Course/path templates with COURSE_ID only need the numeric course id, which differs between boxes; the course is
// resolved by code first ("I resolve the numeric id of course ...") and its id replaces COURSE_ID in the given path.
Given(
  "I am on {string} with the resolved id of course {string}",
  async ({ page }, pathTemplate: string, courseCode: string) => {
    await gotoReliably(page, pathTemplate.replace("COURSE_ID", String(getResolvedCourseId(courseCode))))
  },
)

// Enrols a user through the Vue "Add users" page of the course Users tool
// (/resources/course-users/{node}/subscribe?cid=..&type=5|1), which replaced the legacy
// main/user/subscribe_user.php?keyword=..&type=..&cid=.. picker. The page lists only users NOT yet subscribed (the
// "available" API), so a user that is already in the course is simply absent from the results.
//   strict      -> the user MUST be listed: a fresh registration (fails loudly if the user was already subscribed)
//   idempotent  -> a user that is not listed counts as "already subscribed", like the old `I follow "Register" if it is
//                  visible` did.
// Timing (documented traps of this view, see toolUsers.feature): the view first loads an UNFILTERED list whose late
// response would overwrite a filtered one, so the filter is only typed once that first response arrived, and the
// outcome is read from the filtered API response itself, not from a settle guess. The page does not take a keyword in
// its URL. The course's resource node id is resolved through the API, never hardcoded.
async function subscribeUserToCourse(
  page: Page,
  username: string,
  courseId: number,
  status: number,
  mode: "strict" | "idempotent",
) {
  if (![1, 5].includes(status)) throw new Error(`Invalid course status ${status}: use 5 (learner) or 1 (teacher).`)
  const courseResponse = await page.request.get(`/api/courses/${courseId}`, { headers: { Accept: "application/json" } })
  expect(courseResponse.ok(), `GET /api/courses/${courseId} must succeed`).toBeTruthy()
  const nodeId = (await courseResponse.json())?.resourceNode?.id
  if (!nodeId) throw new Error(`Course ${courseId} has no resource node.`)

  const firstLoad = page.waitForResponse((r) => r.url().includes("/api/course-users/available"), { timeout: 30_000 })
  await page.goto(`/resources/course-users/${nodeId}/subscribe?cid=${courseId}&type=${status}`)
  await firstLoad
  const search = page.locator("#available-user-search")
  await expect(search).toBeVisible()
  await expect(page.locator("table tbody tr").first()).toBeVisible()

  const filtered = page.waitForResponse(
    (r) => r.url().includes("/api/course-users/available") && new URL(r.url()).searchParams.get("search") === username,
    { timeout: 30_000 },
  )
  await search.fill(username)
  await search.press("Enter")
  const body = await (await filtered).json()
  const items: Array<{ id: number; username: string }> = body.items ?? body["hydra:member"] ?? []
  const target = items.find((item) => item.username === username)

  if (!target) {
    if (mode === "strict") {
      throw new Error(`"${username}" is not available to subscribe to course ${courseId} (already subscribed?).`)
    }
    return
  }

  const row = page.locator("tr", { has: page.locator(`#available-user-select-${target.id}`) })
  const register = row.locator('button[title="Register"]')
  await expect(register).toBeVisible()
  const subscribed = page.waitForResponse(
    (r) => r.url().includes("/api/course-users/actions/subscribe") && r.request().method() === "POST",
    { timeout: 30_000 },
  )
  await register.click()
  const response = await subscribed
  expect(response.ok(), `Subscribing "${username}" to course ${courseId} must succeed`).toBeTruthy()
  await expect(page.getByText("subscribed to the course").first()).toBeVisible()
}

// Fresh registration: fails if the user is already subscribed.
Given(
  "I subscribe {string} to the course with id {int} with status {int}",
  async ({ page }, username: string, courseId: number, status: number) => {
    await subscribeUserToCourse(page, username, courseId, status, "strict")
  },
)

Given(
  "I subscribe {string} to the course {string} with status {int}",
  async ({ page }, username: string, courseCode: string, status: number) => {
    await subscribeUserToCourse(page, username, getResolvedCourseId(courseCode), status, "strict")
  },
)

// Fixture enrolment: subscribes the user unless already in the course (status 5 learner, 1 teacher).
Given(
  "I make sure {string} is subscribed to the course with id {int} with status {int}",
  async ({ page }, username: string, courseId: number, status: number) => {
    await subscribeUserToCourse(page, username, courseId, status, "idempotent")
  },
)

// Same, for the course whose home page ("/course/{id}/home") the browser is on.
Given(
  "I make sure {string} is subscribed to the current course with status {int}",
  async ({ page }, username: string, status: number) => {
    const match = new URL(page.url()).pathname.match(/^\/course\/(\d+)\/home$/)
    if (!match) throw new Error("Open the course home page first: the course id is read from its URL.")
    await subscribeUserToCourse(page, username, Number(match[1]), status, "idempotent")
  },
)

// New, for calendarEventLink.feature: opens the course agenda the way a
// learning path item of type calendar_event does (learnpath.class.php,
// buildVueCalendarEventLearningPathUrl): on the day of the event, in the day
// view, with the event shown. The event id is only known through the API.
Given(
  "I open the event {string} from a link to the agenda of course {string}",
  async ({ page }, title: string, courseCode: string) => {
    const courseId = getResolvedCourseId(courseCode)
    const response = await page.request.get(`/api/c_calendar_events?cid=${courseId}&sid=0&gid=0`, {
      headers: { Accept: "application/json" },
    })
    const event = (await response.json()).find((item: { title: string }) => title === item.title)
    if (!event) {
      throw new Error(`The agenda of course ${courseCode} has no event "${title}".`)
    }
    const eventId = String(event.id).replace(/^calendar_event_/, "")
    const date = String(event.startDate).slice(0, 10)
    await gotoReliably(
      page,
      `/resources/ccalendarevent?cid=${courseId}&sid=0&gid=0&date=${date}&view=timeGridDay&event=${eventId}`,
    )
  },
)

// New, for calendarEventRepeat.feature: types a date relative to today into a
// BaseCalendar date field (mm/dd/yyyy, the format of the English interface),
// then closes its overlay by clicking the dialog title, as Escape would close
// the dialog itself.
When(
  "I fill in the date field {string} with the date {int} days from today",
  async ({ page }, id: string, days: number) => {
    const date = new Date()
    date.setDate(date.getDate() + days)
    const pad = (value: number) => String(value).padStart(2, "0")
    await page.locator(`#${id}`).fill(`${pad(date.getMonth() + 1)}/${pad(date.getDate())}/${date.getFullYear()}`)
    await page.locator(".p-dialog-title").first().click()
  },
)

// New, for calendarEventRepeat.feature.
Then("I should see {int} elements {string}", async ({ page }, count: number, selector: string) => {
  await expect(page.locator(selector)).toHaveCount(count, { timeout: 60000 })
})

// New, for calendarEventRepeat.feature: the browser and the platform can be
// on different days near midnight, so the exact number of events can vary.
Then("I should see at least {int} elements {string}", async ({ page }, count: number, selector: string) => {
  await expect.poll(() => page.locator(selector).count(), { timeout: 60000 }).toBeGreaterThanOrEqual(count)
})

// New, for gradebookExcelExport.feature: export buttons are BaseButton links
// whose label is only exposed as their title (icon-only), and the browser
// downloads the file instead of navigating to it.
let lastDownloadPath: string | null = null

When("I download the file from the link {string}", async ({ page }, title: string) => {
  const link = page.locator(`a[title="${title}"]:visible`).first()
  await expect(link).toBeVisible()
  const [download] = await Promise.all([page.waitForEvent("download"), link.click()])
  lastDownloadPath = await download.path()
})

// Restore the server type even if the configuration dump scenario fails.
const configurationDumpServerTypes = new WeakMap<Page, string>()

Given("I enable the configuration dump for this scenario", async ({ page }) => {
  const field = await resolveField(page, "form_server_type")
  const original = await field.inputValue()
  configurationDumpServerTypes.set(page, original)
  if ("test" !== original) {
    await field.selectOption({ value: "test" })
    await pressButton(page, "Save settings")
    await gotoReliably(page, "/admin/settings/platform")
    await expect(await resolveField(page, "form_server_type")).toHaveValue("test")
  }
})

After({ tags: "@configuration-dump-server-type" }, async ({ page }) => {
  const original = configurationDumpServerTypes.get(page)
  if (undefined === original) return

  await gotoReliably(page, "/admin/settings/platform")
  const field = await resolveField(page, "form_server_type")
  if ((await field.inputValue()) !== original) {
    await field.selectOption({ value: original })
    await pressButton(page, "Save settings")
    await gotoReliably(page, "/admin/settings/platform")
    await expect(await resolveField(page, "form_server_type")).toHaveValue(original)
  }
  configurationDumpServerTypes.delete(page)
})

// Binary formats store their strings as-is (Latin-1) or as UTF-16LE (the
// Excel BIFF8 writer always uses the latter), so both encodings are searched.
Then("the downloaded file should contain {string}", async ({}, text: string) => {
  if (!lastDownloadPath) {
    throw new Error('No download recorded yet — use "I download the file from the link ..." first.')
  }
  const content = fs.readFileSync(lastDownloadPath)
  const found = content.includes(Buffer.from(text, "latin1")) || content.includes(Buffer.from(text, "utf16le"))
  expect(found, `"${text}" in the downloaded file`).toBe(true)
})

// New, for exerciseReportFilter.feature. The Vue test pages
// (/resources/exercise/<node>/<exerciseId>/...) no longer link to the legacy
// results page (exercise_report.php), which needs the numeric test id; it is
// read from the current Vue URL together with the course/session context.
When("I go to the legacy results page of the current test", async ({ page }) => {
  // The Vue router may still be switching to the test's own page.
  const testPage = /\/resources\/exercise\/\d+\/(\d+)(\/|$)/
  await page.waitForURL((current) => testPage.test(current.pathname), { timeout: 15000 }).catch(() => {})
  const url = new URL(page.url())
  const match = url.pathname.match(testPage)
  const cid = url.searchParams.get("cid")
  if (!match || !cid) {
    throw new Error(`Could not find a test id and course id in the current URL: ${page.url()}`)
  }
  const sid = url.searchParams.get("sid") || "0"
  await gotoReliably(page, `/main/exercise/exercise_report.php?cid=${cid}&sid=${sid}&exerciseId=${match[1]}`)
})

// Use the configured administrator for issue #8954 only. Do not replace the
// shared `I am a platform administrator` step: other suites depend on admin/admin.
// Never store local credentials in source or in a .feature file.
Given("I am an administrator for issue 8954", async ({ page }) => {
  const username = process.env.ISSUE8954_ADMIN_USER?.trim() || "admin"
  const password = process.env.ISSUE8954_ADMIN_PASSWORD ?? (username === "admin" ? "admin" : "")
  if (!password) {
    throw new Error("Set ISSUE8954_ADMIN_PASSWORD for the selected issue #8954 administrator")
  }
  await loginAs(page, username, password)
})

// Issue #8954: floor-plan access checks and isolated API CRUD regression tests.
// These scenarios target the dedicated Playwright test database only. Never run
// the mutating scenario against a real or shared Chamilo installation.
// A specific branch can be supplied for read-only tests on an existing installation.
// This also keeps negative authorization tests independent of GET /api/branches,
// which a teacher or student may legitimately be unable to list.
async function floorPlanTestBranchId(page: Page): Promise<number> {
  const configuredId = process.env.ISSUE8954_BRANCH_ID?.trim()
  if (configuredId) {
    const id = Number(configuredId)
    if (!Number.isSafeInteger(id) || id < 1) {
      throw new Error("ISSUE8954_BRANCH_ID must be a positive integer")
    }
    return id
  }

  // Same-origin fetch uses the browser's trusted HTTPS connection. Node's
  // APIRequestContext rejects development certificates even when Chromium can
  // navigate the very same site successfully.
  const { status, data } = await page.evaluate(async () => {
    const response = await fetch("/api/branches?itemsPerPage=1", {
      credentials: "same-origin",
      cache: "no-store",
      headers: { Accept: "application/ld+json" },
    })
    return { status: response.status, data: response.ok ? await response.json() : null }
  })
  expect(status, "The current user must be able to list branches, or ISSUE8954_BRANCH_ID must be set").toBe(200)
  const items = Array.isArray(data) ? data : (data?.member ?? data?.["hydra:member"] ?? [])
  expect(items.length, "The Playwright installer must seed one branch").toBeGreaterThan(0)
  const entry = items[0]
  const id = Number(
    entry.id ??
      String(entry["@id"] ?? "")
        .split("/")
        .pop(),
  )
  expect(Number.isSafeInteger(id) && id > 0, "Invalid seeded branch ID").toBeTruthy()
  return id
}

Then("the floor-plan API {string} returns HTTP {int}", async ({ page }, path: string, expectedStatus: number) => {
  const id = await floorPlanTestBranchId(page)
  const url = path.replace("{branchId}", String(id))
  // A browser-origin request carries the same-origin context expected by
  // Chamilo's central CSRF listener; credentials are the logged-in test role.
  const status = await page.evaluate(async (target) => {
    const response = await fetch(target, { credentials: "same-origin", cache: "no-store" })
    return response.status
  }, url)
  expect(status, `GET ${url} must return HTTP ${expectedStatus}`).toBe(expectedStatus)
})

Then("the floor-plan upload without a file returns HTTP {int}", async ({ page }, expectedStatus: number) => {
  const id = await floorPlanTestBranchId(page)
  const url = `/api/branches/${id}/floor-plan/upload`
  const status = await page.evaluate(async (target) => {
    const response = await fetch(target, { method: "POST", credentials: "same-origin", body: new FormData() })
    return response.status
  }, url)
  expect(status, `POST ${url} without a file`).toBe(expectedStatus)
})

When("I open the floor-plan editor of a branch in this portal", async ({ page }) => {
  const id = await floorPlanTestBranchId(page)
  await gotoReliably(page, `/resources/branches/edit?id=${encodeURIComponent(`/api/branches/${id}`)}`)
  await expect(page.locator('input[name="branch_floor_plan_upload"]')).toBeVisible()
  await expect(page.locator('input[name="floor_plan_search"]')).toBeVisible()
})

When("I exercise temporary branch and room polygon CRUD", async ({ page }) => {
  // Only disposable resources are touched. finally cleans up on failures, too.
  // No fixture reset/migration is involved; do not run against shared databases.
  const result = await page.evaluate(async () => {
    type Payload = Record<string, unknown>
    let branchId: number | null = null
    let roomId: number | null = null
    const problems: string[] = []
    const request = async (path: string, method: string, body?: Payload) => {
      const response = await fetch(path, {
        method,
        credentials: "same-origin",
        headers: body
          ? { "Content-Type": "application/ld+json", Accept: "application/ld+json" }
          : { Accept: "application/ld+json" },
        body: body ? JSON.stringify(body) : undefined,
      })
      const raw = await response.text()
      let data: Payload = {}
      try {
        data = JSON.parse(raw) as Payload
      } catch {
        /* a 204 has no body */
      }
      return { status: response.status, data, detail: raw.slice(0, 400) }
    }
    const entityId = (obj: Payload): number =>
      Number(
        obj.id ??
          String(obj["@id"] ?? "")
            .split("/")
            .pop(),
      )
    const check = (ok: boolean, message: string): void => {
      if (!ok) throw new Error(message)
    }
    const original = {
      type: "polygon",
      points: [
        [0.12, 0.18],
        [0.78, 0.2],
        [0.66, 0.72],
      ],
    }
    const updated = {
      type: "polygon",
      points: [
        [0.14, 0.19],
        [0.8, 0.22],
        [0.65, 0.7],
      ],
    }
    const title = `Issue8954 PW ${Date.now()}`
    try {
      const branch = await request("/api/branches", "POST", {
        title,
        description: "Temporary floor plan regression branch",
      })
      check(branch.status === 201, `Branch POST: ${branch.status} ${branch.detail}`)
      branchId = entityId(branch.data)
      check(Number.isInteger(branchId) && branchId > 0, "Branch response had no ID")
      const room = await request("/api/rooms", "POST", {
        title: `${title} room`,
        branch: `/api/branches/${branchId}`,
        floorNumber: 1,
        capacity: 8,
        roomMap: original,
      })
      check(room.status === 201, `Room POST: ${room.status} ${room.detail}`)
      roomId = entityId(room.data)
      check(Number.isInteger(roomId) && roomId > 0, "Room response had no ID")
      const read = await request(`/api/rooms/${roomId}`, "GET")
      check(read.status === 200, `Room GET: ${read.status} ${read.detail}`)
      check(JSON.stringify(read.data.roomMap) === JSON.stringify(original), "Created polygon was not saved")
      const edit = await request(`/api/rooms/${roomId}`, "PUT", {
        title: `${title} room edited`,
        description: "",
        branch: `/api/branches/${branchId}`,
        floorNumber: 1,
        capacity: 8,
        roomMap: updated,
      })
      check(edit.status === 200, `Room PUT: ${edit.status} ${edit.detail}`)
      const reread = await request(`/api/rooms/${roomId}`, "GET")
      check(
        reread.status === 200 && JSON.stringify(reread.data.roomMap) === JSON.stringify(updated),
        "Updated polygon was not persisted",
      )
      const invalid = await request(`/api/rooms/${roomId}`, "PUT", {
        title: `${title} invalid`,
        branch: `/api/branches/${branchId}`,
        roomMap: {
          type: "polygon",
          points: [
            [0, 0],
            [5, 0],
            [0, 1],
          ],
        },
      })
      check(invalid.status === 422, `Out-of-bounds polygon should be rejected with 422; got ${invalid.status}`)
      const unchanged = await request(`/api/rooms/${roomId}`, "GET")
      check(
        unchanged.status === 200 && JSON.stringify(unchanged.data.roomMap) === JSON.stringify(updated),
        "Invalid update changed the stored polygon",
      )
      const clear = await request(`/api/rooms/${roomId}`, "PUT", {
        title: `${title} room edited`,
        description: "",
        branch: `/api/branches/${branchId}`,
        roomMap: null,
      })
      check(clear.status === 200, `Clear polygon PUT: ${clear.status} ${clear.detail}`)
      const cleared = await request(`/api/rooms/${roomId}`, "GET")
      // API Platform omits null properties from the JSON-LD output, so a cleared polygon is absent, not null.
      check(cleared.status === 200 && (cleared.data.roomMap ?? null) === null, "Cleared polygon remains stored")
    } catch (error) {
      problems.push(String(error))
    } finally {
      if (roomId !== null) {
        const deleted = await request(`/api/rooms/${roomId}`, "DELETE")
        if (deleted.status !== 204) problems.push(`Room cleanup: HTTP ${deleted.status} ${deleted.detail}`)
        else {
          const gone = await request(`/api/rooms/${roomId}`, "GET")
          if (gone.status !== 404) problems.push(`Deleted room still reachable: HTTP ${gone.status}`)
        }
      }
      if (branchId !== null) {
        const deleted = await request(`/api/branches/${branchId}`, "DELETE")
        if (deleted.status !== 204) problems.push(`Branch cleanup: HTTP ${deleted.status} ${deleted.detail}`)
      }
    }
    return { problems }
  })
  expect(result.problems, result.problems.join("\n")).toEqual([])
})

// GH #8083: exercise the actual Vue selection and POST payload without sending
// real messages or changing course data. The pre-seeded TEMP course is used only
// to resolve the existing Assignments tool shell route.
const gh8083Reminders = new WeakMap<Page, unknown[]>()

Given("I open the GH8083 assignment reminder page with mock recipients", async ({ page }) => {
  const assignmentId = 9988083
  const recipients = [
    { id: 80831, firstname: "One", lastname: "Student", email: "one@example.invalid" },
    { id: 80832, firstname: "Two", lastname: "Student", email: "two@example.invalid" },
    { id: 80833, firstname: "Three", lastname: "Student", email: "three@example.invalid" },
  ]

  gh8083Reminders.set(page, [])
  const unsubmittedPath = `/assignments/${assignmentId}/unsubmitted-users`
  const reminderPath = `${unsubmittedPath}/email`

  const recordReminder = async (route: Route) => {
    if (route.request().method() !== "POST" || new URL(route.request().url()).pathname !== reminderPath) {
      await route.fallback()
      return
    }
    gh8083Reminders.get(page)?.push(route.request().postDataJSON())
    await route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({ success: true, sent: 2 }),
    })
  }

  // Intercept GET through the browser context because Chamilo's service
  // worker may own the list request. Keep POST protected here as a fallback.
  await page.context().route(`**${unsubmittedPath}*`, async (route) => {
    const path = new URL(route.request().url()).pathname
    if (route.request().method() === "POST" && path === reminderPath) {
      await recordReminder(route)
      return
    }
    if (route.request().method() !== "GET" || path !== unsubmittedPath) {
      await route.fallback()
      return
    }
    await route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({ "hydra:member": recipients, "hydra:totalItems": recipients.length }),
    })
  })

  // Axios sends reminders from the page. Page routing takes precedence over
  // context routing; either interception path fulfills without real mail.
  await page.route(`**${reminderPath}*`, recordReminder)
  await page.route(`**/api/c_assignments/${assignmentId}*`, (route) =>
    route.fulfill({
      status: 200,
      contentType: "application/json",
      body: JSON.stringify({ id: assignmentId, title: "Reminder test assignment" }),
    }),
  )

  await page
    .locator("a.course-tool__title")
    .filter({ hasText: /^\s*Assignments\s*$/ })
    .first()
    .click()
  await expect(page).toHaveURL(/\/resources\/assignment\/\d+/)
  const url = new URL(page.url())
  url.pathname = `${url.pathname.replace(/\/$/, "")}/${assignmentId}/missing`
  await gotoReliably(page, url.pathname + url.search)
  await expect(page.getByText("Reminder test assignment")).toBeVisible({ timeout: 8_000 })
})

Then("the GH8083 selected-reminder button is disabled", async ({ page }) => {
  await expect(page.getByRole("button", { name: "Remind all selected users" })).toBeDisabled()
})

When("I select GH8083 reminder recipients {string} and {string}", async ({ page }, first: string, second: string) => {
  for (const name of [first, second]) {
    const email = `${name.split(" ").pop()?.toLowerCase()}@example.invalid`
    await page.getByRole("row").filter({ hasText: email }).locator('input[type="checkbox"]').check({ force: true })
  }
})

When("I confirm the GH8083 selected reminder", async ({ page }) => {
  await page.getByRole("button", { name: "Remind all selected users" }).click()
  await page.locator(".p-confirmdialog").getByRole("button", { name: "Yes" }).click()
})

When("I send the GH8083 reminder to all", async ({ page }) => {
  await page.getByRole("button", { name: "Send email to all" }).click()
})

Then("the GH8083 reminder request contains only student IDs {string}", async ({ page }, ids: string) => {
  await expect.poll(() => gh8083Reminders.get(page)?.length).toBe(1)
  const requests = gh8083Reminders.get(page) as Array<{ userIds?: number[] }>
  expect(requests[0].userIds).toEqual(ids.split(",").map(Number))
})

Then("the GH8083 reminder request contains no user IDs", async ({ page }) => {
  await expect.poll(() => gh8083Reminders.get(page)?.length).toBe(1)
  const requests = gh8083Reminders.get(page) as Array<{ userIds?: number[] }>
  expect(requests[0]).toEqual({})
})

// GH1712: Check the Vue controls against the authorised form data without changing the course.
Then("the GH1712 announcement controls should match the available recipients", async ({ page }) => {
  const cid = new URL(page.url()).searchParams.get("cid")
  if (!cid) {
    throw new Error("The announcement form has no course context")
  }

  const response = await page.request.get(`/api/announcement/form?cid=${encodeURIComponent(cid)}`)
  expect(response.ok(), "Announcement form data must be available to the course editor").toBe(true)
  const form = await response.json()
  const hasGroups = Array.isArray(form.recipientOptions) && form.recipientOptions.some((item) => item.type === "group")

  await expect(page.locator("#announcement_recipients")).toHaveCount(1)
  await expect(page.locator("#announcement_groups")).toHaveCount(hasGroups ? 1 : 0)
  await expect(page.locator("#announcement_class")).toHaveCount(form.classes?.length ? 1 : 0)
  await expect(page.locator("#announcement_send_to_users_in_sessions")).toHaveCount(
    form.sendToSessionsAvailable ? 1 : 0,
  )
})

// Not ported — new, for admin/userRemoteService.feature. A learner must be refused a page that only the
// administration screen links to (the iframe page of a service reserved to teachers), and its id comes
// from the row the scenario just created: remember the href as the administrator sees it, then open it
// as another user. The value survives across scenarios because the suite runs one file at a time.
let rememberedLinkHref: string | null = null

When("I remember the link {string} in the row for {string}", async ({ page }, selector: string, rowText: string) => {
  const row = page.locator("tr").filter({ has: page.getByText(rowText, { exact: true }) })
  const href = await row.locator(selector).first().getAttribute("href")
  expect(href, `The row for "${rowText}" must have a link matching ${selector}`).toBeTruthy()
  rememberedLinkHref = href
})

Given("I am on the remembered link", async ({ page }) => {
  if (!rememberedLinkHref) {
    throw new Error('No link remembered — run "I remember the link ... in the row for ..." first.')
  }
  await gotoReliably(page, rememberedLinkHref)
})

// Not ported — new, for skill.feature. Skill ids are never stable (the platform ships a Root skill,
// other features create skills, earlier runs leave theirs behind), so the scenarios address a skill
// by title: this remembers the id of the NEWEST skill with exactly that title (the one the running
// feature just created) and "I am on ... with the remembered skill id" substitutes it for SKILL_ID.
let lastRememberedSkillId: string | null = null
const rememberedSkillIds: Record<string, string> = {}

When("I remember the id of the skill {string}", async ({ page }, title: string) => {
  const response = await page.request.get(`/api/skills?title=${encodeURIComponent(title)}&itemsPerPage=100`, {
    headers: { Accept: "application/ld+json" },
  })
  expect(response.ok(), `GET /api/skills?title=${title} must succeed`).toBe(true)
  const body = await response.json()
  const members = (body["hydra:member"] ?? body.member ?? []) as Array<{ id: number; title: string }>
  const ids = members.filter((skill) => skill.title === title).map((skill) => Number(skill.id))
  if (!ids.length) {
    throw new Error(`No skill titled "${title}" found`)
  }
  lastRememberedSkillId = String(Math.max(...ids))
  rememberedSkillIds[title] = lastRememberedSkillId
})

Given("I am on {string} with the remembered skill id", async ({ page }, pathTemplate: string) => {
  if (!lastRememberedSkillId) {
    throw new Error('No skill id remembered — run "I remember the id of the skill ..." first.')
  }
  await gotoReliably(page, pathTemplate.replace("SKILL_ID", lastRememberedSkillId))
})

// Not ported — new, for skill.feature. The wheel's segments carry data-skill-id, which is how a
// scenario addresses ITS OWN skill (remembered by its original title, before a rename) instead of a
// title other features may share ("skill1 Edited" vs the learner report's tree skills).
// A segment that is its parent's only child is a full ring, so the middle of its bounding box lies
// on the wheel's centre (the "go back" circle) and a pointer click lands on that circle instead;
// the segment is a role="button" that also reacts to Enter, which is how a keyboard user activates it.
function skillsWheelNode(page: Page, title: string) {
  const id = rememberedSkillIds[title]
  if (!id) {
    throw new Error(`No skill id remembered for "${title}" — run "I remember the id of the skill ..." first.`)
  }

  return page.locator(`[data-skill-interaction-layer] [role="button"][data-skill-id="${id}"]`).first()
}

Then("I should see the skills wheel node of the skill {string}", async ({ page }, title: string) => {
  await expect(skillsWheelNode(page, title)).toBeVisible()
})

When("I activate the skills wheel node of the skill {string}", async ({ page }, title: string) => {
  const node = skillsWheelNode(page, title)
  await node.focus()
  await page.keyboard.press("Enter")
})

// The completion-notification API's real authorization, progress and message persistence are
// covered by LearningPathCompletionNotificationTest. Isolate its response here to cover the Vue
// button without modifying a platform setting or sending real e-mails from a browser test.
Given("the learning path completion notification state is {string}", async ({ page }, state: string) => {
  if (!["hidden", "incomplete", "complete", "rejected"].includes(state)) {
    throw new Error(`Unknown learning path notification state: ${state}`)
  }
  await page.route("**/api/learning_paths/completion-notification*", async (route) => {
    if (route.request().method() === "GET") {
      await route.fulfill({ json: { visible: state !== "hidden", canSend: ["complete", "rejected"].includes(state) } })
      return
    }
    if (route.request().method() === "POST") {
      if (state === "rejected") {
        // A rejected request must show the domain message even without a JSON error detail.
        await route.fulfill({ status: 422, contentType: "text/html", body: "Unprocessable Entity" })
      } else {
        await route.fulfill({ status: 204 })
      }
      return
    }
    await route.continue()
  })
})

Then("the learning path completion notification button is {string}", async ({ page }, state: string) => {
  const button = page.getByRole("button", { name: "I have finished the lessons, notify the teacher" })
  if (state === "hidden") {
    await expect(button).toHaveCount(0)
  } else if (state === "disabled" || state === "enabled") {
    await expect(button).toBeVisible()
    const headerButton = page.locator(".section-header__actions").getByRole("button", {
      name: "I have finished the lessons, notify the teacher",
    })
    await expect(headerButton).toBeVisible()
    if (state === "disabled") {
      await expect(headerButton).toBeDisabled()
    } else {
      await expect(headerButton).toBeEnabled()
    }
  } else {
    throw new Error(`Unknown learning path notification button state: ${state}`)
  }
})

// The native video bookmark API is covered with real persistence in LearningPathVideoResumeTest.
// Mock only the runtime transport here so browser tests create no shared course or tracking data.
const videoResumeState = new WeakMap<Page, { position: number; active: number; writes: number }>()

Given("I open a native video learning path in {string} mode", async ({ page }, mode: string) => {
  if (!["embedded", "impress"].includes(mode)) {
    throw new Error(`Unsupported display mode: ${mode}`)
  }
  await gotoReliably(page, "/main/course_home/redirect.php?cidReq=TEMP")
  const courseId = /\/course\/(\d+)\/home/.exec(new URL(page.url()).pathname)?.[1]
  expect(courseId).toBeTruthy()
  await page
    .locator("a.course-tool__title")
    .filter({ hasText: /^\s*Learning paths\s*$/ })
    .first()
    .click()
  await page.waitForURL(/\/resources\/lp\/\d+/)
  const nodeId = /\/resources\/lp\/(\d+)/.exec(new URL(page.url()).pathname)?.[1]
  expect(nodeId).toBeTruthy()
  const lpId = 999999991
  const mediaUrl = "/__playwright__/lp-video-resume.webm"
  const state = { position: 35, active: 101, writes: 0 }
  videoResumeState.set(page, state)
  const media = fs.readFileSync(path.join(repoRoot, "tests/playwright/fixtures/lp-video-resume.webm"))
  await page.route(`**${mediaUrl}`, async (route) => {
    const range = /^bytes=(\d+)-(\d*)$/.exec(route.request().headers()["range"] ?? "")
    const start = range ? Number(range[1]) : 0
    const end = range && range[2] ? Math.min(Number(range[2]), media.length - 1) : media.length - 1
    if (start > end) {
      await route.fulfill({ status: 416, headers: { "content-range": `bytes */${media.length}` } })
      return
    }
    await route.fulfill({
      status: range ? 206 : 200,
      contentType: "video/webm",
      headers: {
        "accept-ranges": "bytes",
        "content-length": String(end - start + 1),
        ...(range ? { "content-range": `bytes ${start}-${end}/${media.length}` } : {}),
      },
      body: media.subarray(start, end + 1),
    })
  })
  await page.route("**/__playwright__/lp-video-resume-document", (route) =>
    route.fulfill({ contentType: "text/html", body: "<h1>QA document</h1>" }),
  )
  await page.route(`**/api/learning_paths/${lpId}/runtime**`, async (route) => {
    const request = route.request()
    const pathname = new URL(request.url()).pathname
    if (request.method() === "POST") {
      const data = request.postDataJSON()
      if (pathname.endsWith("/item")) {
        state.active = Number(data.itemId)
      } else if (pathname.endsWith("/sync") && data.videoResumeItemViewId === 201 && state.active === 101) {
        state.position = Number(data.videoResumePosition)
        state.writes += 1
      }
      await route.fulfill({ status: 204 })
      return
    }
    const active = Number(new URL(request.url()).searchParams.get("itemId")) || state.active
    await route.fulfill({
      json: {
        lpId,
        title: "Video resume QA",
        lpType: 1,
        runtimeSupported: true,
        canEdit: false,
        canManage: false,
        displayMode: mode,
        currentAttempt: 1,
        currentItemId: active,
        currentItemAttempt: 1,
        previousItemId: active === 102 ? 101 : 0,
        nextItemId: active === 101 ? 102 : 0,
        videoResumeItemViewId: active === 101 ? 201 : 0,
        videoResumePosition: active === 101 ? state.position : 0,
        contentUrl: active === 101 ? mediaUrl : "/__playwright__/lp-video-resume-document",
        items: [
          { id: 101, title: "QA video", itemType: "video", available: true, isSection: false },
          { id: 102, title: "QA document", itemType: "document", available: true, isSection: false },
        ],
      },
    })
  })
  await gotoReliably(page, `/resources/lp/${nodeId}/${lpId}/runtime?cid=${courseId}&sid=0&gid=0`)
})

Then("the native video should resume at {int} seconds", async ({ page }, position: number) => {
  const video = page.locator("video.lp-runtime-video, video.lp-impress-frame")
  await expect(video).toBeVisible()
  await expect
    .poll(async () =>
      video.evaluate((element) => {
        const media = element as HTMLVideoElement
        return media.readyState >= 1 ? Math.round(media.currentTime) : -1
      }),
    )
    .toBe(position)
})

When("I seek the native video to {int} seconds", async ({ page }, position: number) => {
  const video = page.locator("video.lp-runtime-video, video.lp-impress-frame")
  const state = videoResumeState.get(page)!
  const previousWrites = state.writes
  await video.evaluate((element, seconds) => {
    ;(element as HTMLVideoElement).currentTime = seconds
  }, position)
  await expect.poll(() => state.writes).toBeGreaterThan(previousWrites)
  await expect.poll(() => state.position).toBe(position)
})

When("I reload the native video learning path", async ({ page }) => {
  await page.reload()
})

When("I navigate {string} in the video learning path", async ({ page }, direction: string) => {
  const selector =
    direction === "next"
      ? "#lp-runtime-navigation-next, .lp-impress-edge--next"
      : "#lp-runtime-navigation-previous, .lp-impress-edge--previous"
  await page.locator(selector).click()
  if (direction === "next") {
    await expect(page.locator("iframe[title='QA document']")).toBeVisible()
  } else {
    await expect(page.locator("video.lp-runtime-video, video.lp-impress-frame")).toBeVisible()
  }
})

// Scratch previews are opt-in and the external project host is not a CI dependency.
// Override only these two client configuration values for this browser, not the database.
Given(
  "Scratch previews in this browser have HTML {string} and iframe {string}",
  async ({ page }, html: string, iframe: string) => {
    await page.route(/\/platform-config\/list(?:\?.*)?$/, async (route) => {
      const response = await route.fetch()
      if (!response.ok()) {
        await route.fulfill({ response })
        return
      }
      const data = await response.json()
      await route.fulfill({
        response,
        json: {
          ...data,
          settings: {
            ...data.settings,
            "editor.enabled_insertHtml": html,
            "editor.enable_iframe_inclusion": iframe,
          },
        },
      })
    })
    await page.route(/^https:\/\/scratch\.mit\.edu\/projects\/\d+\/embed$/, async (route) => {
      await route.fulfill({
        contentType: "text/html",
        body: '<!doctype html><button id="run" onclick="this.textContent=\'Project running\'">Run project</button>',
      })
    })
  },
)

Then("the Scratch {string} preview should open project {string}", async ({ page }, kind: string, id: string) => {
  const preview = page.locator(`[data-scratch-preview="${kind}"]`)
  const frame = preview.locator("iframe")
  await expect(preview).toBeVisible()
  await expect(preview.getByRole("link", { name: "Open in Scratch" })).toHaveAttribute(
    "href",
    `https://scratch.mit.edu/projects/${id}/`,
  )
  await expect(frame).toHaveCount(0)
  await preview.getByRole("button", { name: "Preview Scratch project", exact: true }).click()
  await expect(frame).toHaveAttribute("src", `https://scratch.mit.edu/projects/${id}/embed`)
  await expect(frame).toHaveAttribute("sandbox", "allow-scripts allow-same-origin")
  await expect(frame).toHaveAttribute("referrerpolicy", "no-referrer")
  const run = preview.frameLocator("iframe").getByRole("button", { name: "Run project" })
  await run.click()
  await expect(preview.frameLocator("iframe").getByRole("button", { name: "Project running" })).toBeVisible()
  await preview.getByRole("button", { name: "Hide preview", exact: true }).click()
  await expect(frame).toHaveCount(0)
})

Then("the Scratch {string} preview should be unavailable", async ({ page }, kind: string) => {
  const preview = page.locator(`[data-scratch-preview="${kind}"]`)
  await expect(preview).toBeVisible()
  await expect(preview.getByRole("link", { name: "Open in Scratch" })).toBeVisible()
  await expect(preview.getByRole("button", { name: "Preview Scratch project", exact: true })).toHaveCount(0)
  await expect(preview.locator("iframe")).toHaveCount(0)
})

// Not ported — new, for pendingAssignments.feature. A feature that changes a platform setting to test it must
// leave the setting as it found it, and that value differs from box to box (display.show_tabs is a JSON object
// an administrator edits): remember the field's value before the change, put it back at the end.
const rememberedFieldValues: Record<string, string> = {}

When("I remember the value of the field {string}", async ({ page }, field: string) => {
  rememberedFieldValues[field] = await (await resolveField(page, field)).inputValue()
})

When("I restore the remembered value of the field {string}", async ({ page }, field: string) => {
  if (!(field in rememberedFieldValues)) {
    throw new Error(`No value remembered for "${field}" — run "I remember the value of the field ..." first.`)
  }
  await fillReliably(await resolveField(page, field), rememberedFieldValues[field])
})

// New, for toolLp.feature: a date chosen in a calendar depends on the day of the run.
Then("the field {string} should have the remembered value", async ({ page }, field: string) => {
  if (!(field in rememberedFieldValues)) {
    throw new Error(`No value remembered for "${field}" — run "I remember the value of the field ..." first.`)
  }
  await expect(await resolveField(page, field)).toHaveValue(rememberedFieldValues[field])
})

// Turns on main menu entries (comma-separated keys) in the "Main menu entries" JSON (display.show_tabs),
// keeping every other entry as it is.
When("I enable the menu entries {string} in the field {string}", async ({ page }, keys: string, field: string) => {
  const locator = await resolveField(page, field)
  const config = JSON.parse((await locator.inputValue()) || "{}")
  config.menu = config.menu || {}
  for (const key of keys.split(",").map((k) => k.trim())) {
    config.menu[key] = true
  }
  await fillReliably(locator, JSON.stringify(config))
})

// #1559: use the existing course fixture, with a deterministic in-browser image response.
// The fixture is not uploaded to the server and never creates a personal file.
const imageMap1559State = new WeakMap<Page, { original: string; listUrl?: string; title?: string }>()
const imageMap1559Image =
  "iVBORw0KGgoAAAANSUhEUgAAAUAAAACgCAIAAADywSLLAAABa0lEQVR42u3TQQ0AMAgAsTH/ZtCCBYQgghdJK+GSi6x+wE1fAjAwYGDAwGBgwMCAgQEDg4EBAwMGBgMDBgYMDBgYDAwYGDAwYGAwMGBgwMBgYMDAgIEBA4OBAQMDBgYMDAYGDAwYGAwMGBgwMGBgMDBgYMDAYGDAwICBAQODgQEDAwYGDAwGBgwMGBgMDBgYMDBgYDAwYGDAwICBwcCAgQEDg4EBAwMGBgwMBgYMDBgYMDAYGDAwYGAwMGBgwMCAgcHAgIEBA4OBAQMDBgYMDAYGDAwYGDAwGBgwMGBgMDBgYMDAgIHBwICBAQMDBgYDAwYGDAwGBgwMGBgwMBgYMDBgYMDAYGDAwICBwcCAgQEDAwYGAwMGBgwMBgYMDBgYMDAYGDAwYGDAwGBgwMCAgcHAgIEBAwMGBgMDBgYMDBgYDAwYGDAwGBgwMGBgwMBgYMDAgIHBwICBAQMDBgYDAwYGDAwYGAwMGBjYGWNuA6hFo0Y/AAAAAElFTkSuQmCC"
const imageMap1559Path = "/img/chamilo-image-map-1559-fixture.png"
const imageMap1559Editor = "item_content"

Given("I remember the original image map setting", async ({ page }) => {
  await page.goto("/admin/settings/editor")
  const field = await resolveField(page, "form_enabled_imgmap")
  imageMap1559State.set(page, { original: await field.inputValue() })
})

Given("I set image map authoring to {string}", async ({ page }, value: string) => {
  await page.goto("/admin/settings/editor")
  const field = await resolveField(page, "form_enabled_imgmap")
  await field.selectOption({ value })
  await pressButton(page, "Save settings")
  await page.waitForLoadState("domcontentloaded")
  await expect.poll(async () => (await resolveField(page, "form_enabled_imgmap")).inputValue()).toBe(value)
})

async function imageMap1559Html(page: Page) {
  return page.evaluate((id) => (window as any).tinymce?.get(id)?.getContent() || "", imageMap1559Editor)
}

async function imageMap1559Ready(page: Page) {
  await page.waitForFunction((id) => Boolean((window as any).tinymce?.get(id)?.initialized), imageMap1559Editor)
}

When("I prepare the image map document {string}", async ({ page }, title: string) => {
  await page.waitForURL((url) => /^\/resources\/document\/\d+\/?$/.test(url.pathname))
  const state = imageMap1559State.get(page)
  if (!state) throw new Error("The image map setting was not recorded.")
  state.listUrl = page.url()
  state.title = title
  await page
    .context()
    .route(`**${imageMap1559Path}`, (route) =>
      route.fulfill({ contentType: "image/png", body: Buffer.from(imageMap1559Image, "base64") }),
    )
  const url = new URL(page.url())
  url.pathname = `${url.pathname.replace(/\/$/, "")}/create`
  await page.goto(url.toString())
  await expect(page.locator("#title")).toBeVisible()
  await page.locator("#title").fill(title)
  await imageMap1559Ready(page)
  await page.evaluate(
    ({ id, src }) => {
      const editor = (window as any).tinymce.get(id)
      editor.setContent(
        `<p><img src="${src}" width="320" height="160" alt="Image map fixture" style="max-width:100%;height:auto"></p><p id="map-target">Target</p>`,
      )
      editor.fire("change")
    },
    { id: imageMap1559Editor, src: imageMap1559Path },
  )
})

async function openImageMap1559(page: Page) {
  await imageMap1559Ready(page)
  await page.waitForFunction((id) => {
    const editor = (window as any).tinymce?.get(id)
    const image = editor?.getBody()?.querySelector('img[alt="Image map fixture"]')
    return Boolean(image?.naturalWidth)
  }, imageMap1559Editor)
  await page.evaluate((id) => {
    const editor = (window as any).tinymce.get(id)
    editor.focus()
    editor.selection.select(editor.getBody().querySelector('img[alt="Image map fixture"]'))
    editor.nodeChanged()
  }, imageMap1559Editor)
  const toolbar = page.locator(".tox-tinymce").getByRole("button", { name: "Image map", exact: true })
  await expect(toolbar).toBeVisible()
  await toolbar.click()
  const dialog = page.getByRole("dialog").filter({ hasText: "Image map editor" })
  await expect(dialog).toBeVisible()
  return dialog
}

When("I author three image map areas", async ({ page }) => {
  const dialog = await openImageMap1559(page)
  const canvas = dialog.locator("canvas")
  const box = await canvas.boundingBox()
  if (!box) throw new Error("The image map preview is missing.")
  await canvas.click({ position: { x: box.width / 16, y: box.height / 8 } })
  await canvas.click({ position: { x: (box.width * 5) / 16, y: box.height / 2 } })
  await expect(dialog.getByLabel("Coordinates")).toHaveValue(/^\d+,\d+,\d+,\d+$/)
  await dialog.getByLabel("Coordinates").fill("20,20,100,80")
  await dialog.getByLabel("URL", { exact: true }).fill("javascript:alert(1)")
  await dialog.getByLabel("Alternative text").fill("Rectangle")
  await dialog.getByRole("button", { name: "Add or update area" }).click()
  await expect(dialog.getByRole("alert")).toHaveText("Enter a valid URL.")
  await dialog.getByLabel("URL", { exact: true }).fill("#map-target")
  await dialog.getByRole("button", { name: "Add or update area" }).click()
  for (const [shape, coords, label] of [
    ["circle", "160,80,20", "Circle"],
    ["poly", "200,20,280,20,260,100", "Polygon"],
  ]) {
    await dialog.getByRole("button", { name: "New area", exact: true }).click()
    await dialog.getByLabel("Shape").selectOption(shape)
    await dialog.getByLabel("Coordinates").fill(coords)
    await dialog.getByLabel("URL", { exact: true }).fill("#map-target")
    await dialog.getByLabel("Alternative text").fill(label)
    await dialog.getByRole("button", { name: "Add or update area" }).click()
  }
  await dialog.getByRole("button", { name: "Save", exact: true }).click()
  await expect(dialog).toHaveCount(0)
})

Then("the image map editor should contain {int} areas", async ({ page }, count: number) => {
  await imageMap1559Ready(page)
  await expect
    .poll(async () => {
      const html = await imageMap1559Html(page)
      return (html.match(/<area\b/gi) || []).length
    })
    .toBe(count)
  expect(await imageMap1559Html(page)).toContain("usemap=")
})

When("I update and remove image map areas", async ({ page }) => {
  const dialog = await openImageMap1559(page)
  await dialog.getByLabel("Areas").selectOption("1")
  await dialog.getByLabel("Alternative text").fill("Updated circle")
  await dialog.getByRole("button", { name: "Add or update area" }).click()
  await dialog.getByLabel("Areas").selectOption("2")
  await dialog.getByRole("button", { name: "Remove area" }).click()
  await dialog.getByRole("button", { name: "Save", exact: true }).click()
  await expect(dialog).toHaveCount(0)
  expect(await imageMap1559Html(page)).toContain("Updated circle")
})

Then("image map authoring is unavailable", async ({ page }) => {
  await imageMap1559Ready(page)
  await expect(page.locator(".tox-tinymce").getByRole("button", { name: "Image map", exact: true })).toHaveCount(0)
})

async function imageMap1559DocumentUrl(page: Page, title: string) {
  await page.waitForURL((url) => /^\/resources\/document\/\d+\/?$/.test(url.pathname))
  const row = page.locator(".p-datatable tbody tr").filter({ hasText: title })
  const link = row.getByRole("link", { name: title, exact: true })
  await expect(link).toBeVisible()
  const href = await link.getAttribute("href")
  if (!href) throw new Error("Missing saved image map document URL.")
  const url = new URL(href, page.url())
  if (url.origin !== new URL(page.url()).origin) throw new Error("Unexpected external document URL.")
  return url.toString()
}

Then(
  "the saved image map document {string} should contain {int} areas",
  async ({ page }, title: string, count: number) => {
    const response = await page.request.get(await imageMap1559DocumentUrl(page, title))
    expect(response.ok()).toBeTruthy()
    const html = await response.text()
    expect((html.match(/<area\b/gi) || []).length).toBe(count)
    expect(html).toContain("usemap=")
    expect(html).toContain("data-chamilo-map-width")
    expect(html).not.toContain("javascript:alert(1)")
    if (count === 2) expect(html).toContain("Updated circle")
  },
)

Then("the learner can click a resized image map in {string}", async ({ page }, title: string) => {
  const url = await imageMap1559DocumentUrl(page, title)
  const row = page.locator(".p-datatable tbody tr").filter({ hasText: title })
  await expect(row.getByTitle("Edit")).toHaveCount(0)
  const viewer = await page.context().newPage()
  try {
    await viewer.goto(url)
    const image = viewer.locator('img[alt="Image map fixture"]')
    await expect(image).toBeVisible()
    await image.evaluate((node: HTMLImageElement) => {
      node.style.width = "160px"
      node.style.height = "80px"
    })
    await expect(viewer.locator('area[shape="rect"]')).toHaveAttribute("coords", "10,10,50,40")
    await image.click({ position: { x: 20, y: 20 } })
    await expect.poll(() => new URL(viewer.url()).hash).toBe("#map-target")
  } finally {
    await viewer.close()
  }
})

After({ tags: "@image-map-1559" }, async ({ page }) => {
  const state = imageMap1559State.get(page)
  if (!state) return
  await loginAs(
    page,
    process.env.PLAYWRIGHT_ADMIN_USERNAME || "admin",
    process.env.PLAYWRIGHT_ADMIN_PASSWORD || process.env.PLAYWRIGHT_ADMIN_USERNAME || "admin",
  )
  try {
    if (state.title && state.listUrl) {
      await page.goto(state.listUrl)
      const row = page.locator(".p-datatable tbody tr").filter({ hasText: state.title })
      await page.locator(".p-datatable").waitFor({ state: "visible" })
      if (await row.count()) {
        await row.getByTitle("Delete").click()
        await page.getByRole("button", { name: "Yes", exact: true }).click()
        await expect(row).toHaveCount(0)
      }
    }
  } finally {
    await page.goto("/admin/settings/editor")
    const field = await resolveField(page, "form_enabled_imgmap")
    if ((await field.inputValue()) !== state.original) {
      await field.selectOption({ value: state.original })
      await pressButton(page, "Save settings")
    }
    imageMap1559State.delete(page)
  }
})

// New, for toolSurveyExportByClass.feature: the selection column of the survey list holds
// a native checkbox in every row the user can manage. The row is named by its own text.
When("I select the survey {string} in the survey list", async ({ page }, title: string) => {
  const row = page.locator(".p-datatable tbody tr").filter({ has: page.getByText(title, { exact: true }) })
  await row.locator('input[type="checkbox"]').first().check()
})

// New, for toolSurveyExportByClass.feature: a BaseButton with a visible label and a target URL
// is an <a> whose title is only set for icon-only buttons, so it is found by its text.
When("I download the file from the labelled link {string}", async ({ page }, label: string) => {
  const link = page.locator("a:visible", { hasText: label }).first()
  await expect(link).toBeVisible()
  const [download] = await Promise.all([page.waitForEvent("download"), link.click()])
  lastDownloadPath = await download.path()
  lastDownloadName = download.suggestedFilename()
})

let lastDownloadName: string | null = null

// An .xlsx file is a zip archive: its workbook part must be there and list the sheet names.
Then("the downloaded file should be the spreadsheet {string}", async ({}, fileName: string) => {
  if (!lastDownloadPath) {
    throw new Error('No download recorded yet — use "I download the file from the labelled link ..." first.')
  }
  expect(lastDownloadName).toBe(fileName)
  const content = fs.readFileSync(lastDownloadPath)
  expect(content.subarray(0, 2).toString("latin1"), "zip signature of the workbook").toBe("PK")
  expect(content.includes(Buffer.from("xl/workbook.xml", "latin1")), "workbook part in the archive").toBe(true)
})

// --- Session-lost dialog (SessionReloginDialog.vue) ---------------------------------------------
//
// The server session is killed by dropping its cookie, exactly what an expired or garbage-collected
// session looks like to the browser, and WITHOUT navigating: the point of the dialog is the page the
// user is already on. The SPA only notices on its next API call, so wake its presence heartbeat the
// way coming back to a hidden tab does (SessionExpirationWarning.vue runs it on `visibilitychange`).
When("my server session expires while I stay on the page", async ({ page }) => {
  await page.context().clearCookies({ name: "chamilo2" })
  await page.context().clearCookies({ name: "ch_remember_me" })
  await page.evaluate(() => document.dispatchEvent(new Event("visibilitychange")))
})

// Scoped to the dialog: the page behind it may render its own inputs with the same ids.
When(
  "I sign back in from the session dialog as {string} with password {string}",
  async ({ page }, username: string, password: string) => {
    const dialog = page.locator(".p-dialog:visible")
    await dialog.locator("#login").fill(username)
    await dialog.locator("input#password").fill(password)
    await dialog.locator("button[type='submit']").click()
  },
)

Then("the session dialog should be visible", async ({ page }) => {
  await expect(page.locator(".p-dialog:visible #login")).toBeVisible({ timeout: 15_000 })
})

Then("the session dialog should not be visible", async ({ page }) => {
  await expect(page.locator(".p-dialog:visible #login")).toHaveCount(0, { timeout: 15_000 })
})

// /account/home embeds `"username":"<user>"` only for an authenticated session (see loginAs()).
Then("the server session should belong to {string}", async ({ page }, username: string) => {
  await expect
    .poll(
      async () => {
        const response = await page.request.get("/account/home")
        const body = response.ok() ? await response.text() : ""

        return body.match(/"username":"([^"]+)"/)?.[1] ?? null
      },
      { timeout: 15_000 },
    )
    .toBe(username)
})

// Absence needs a waiting period: the follow-up denial of a dead session arrives after the dialog.
Then("I should not see {string} within {int} seconds", async ({ page }, text: string, seconds: number) => {
  await page.waitForTimeout(seconds * 1000)
  await expect(page.getByText(text, { exact: false })).toHaveCount(0)
})

// Platform user exports are real binary downloads from the new Symfony endpoint.
When("I export users and verify the {string} file with headers", async ({ page }, format: string) => {
  await verifyUserExportDownload(page, format, true)
})

When("I export users and verify the {string} file without headers", async ({ page }, format: string) => {
  await verifyUserExportDownload(page, format, false)
})

async function verifyUserExportDownload(page: Page, format: string, header: boolean) {
  const includeLastLogin = await page.locator("input[name='addlastlogin']").isChecked()
  const button = page.locator("button[name='export_users']")
  await expect(button).toBeEnabled()
  const [download] = await Promise.all([page.waitForEvent("download"), button.click()])
  expect(download.suggestedFilename()).toMatch(new RegExp(`^export_users_.*\\.${format}$`))
  lastDownloadPath = await download.path()
  const content = fs.readFileSync(lastDownloadPath)
  expect(content.length).toBeGreaterThan(0)
  if (format === "xlsx") {
    expect(content.subarray(0, 2).toString()).toBe("PK")
    return
  }
  const text = content.toString("utf8")
  if (format === "xml") {
    expect(text.startsWith("<?xml")).toBe(true)
    expect(text.includes("<Contacts>")).toBe(true)
    expect(text.includes("<Password>")).toBe(false)
    expect(text.includes("<Active>")).toBe(true)
    expect(text.includes("<ExpiryDate>")).toBe(true)
    expect(text.includes("<LastLogin>")).toBe(includeLastLogin)
    return
  }
  const firstLine = text.split(/\r?\n/, 1)[0]
  if (header) {
    expect(
      firstLine.startsWith(
        "UserId,LastName,FirstName,Email,UserName,AuthSource,Status,OfficialCode,PhoneNumber,RegistrationDate,Active,ExpiryDate",
      ),
    ).toBe(true)
    expect(firstLine.split(",").includes("Password")).toBe(false)
    expect(firstLine.split(",").includes("LastLogin")).toBe(includeLastLogin)
  } else {
    expect(firstLine.startsWith("UserId,")).toBe(false)
  }
}

Then("the user export endpoints should deny access", async ({ page }) => {
  for (const method of ["GET", "POST"] as const) {
    const response = await page.request.fetch("/admin/user-export-data", {
      method,
      maxRedirects: 0,
      ...(method === "POST"
        ? {
            form: { format: "csv", header: "1", courseId: "0", sessionId: "0" },
            headers: { "Sec-Fetch-Site": "same-origin" },
          }
        : {}),
    })
    expect([302, 303, 401, 403]).toContain(response.status())
    expect(response.headers()["content-disposition"]).toBeUndefined()
  }
})

Then("invalid user export requests should be rejected", async ({ page }) => {
  for (const [form, status] of [
    [{ format: "invalid", courseId: "0", sessionId: "0" }, 400],
    [{ format: "csv", courseId: "0", sessionId: "1" }, 400],
    [{ format: "csv", courseId: "2147483647", sessionId: "0" }, 404],
  ] as const) {
    const response = await page.request.post("/admin/user-export-data", {
      form: { ...form, header: "1" },
      headers: { "Sec-Fetch-Site": "same-origin" },
      maxRedirects: 0,
    })
    expect(response.status()).toBe(status)
    expect(response.headers()["content-disposition"]).toBeUndefined()
  }
})

// Administrative user import fixtures are unique and never send emails.
const userImportFixtures = new WeakMap<Page, { username: string; ids: Set<number> }>()

Then("the modern user import page is displayed", async ({ page }) => {
  await expect(page).toHaveURL(/\/admin\/user-import(?:[?#]|$)/)
  await expect(page.locator('input[name="import_file"]')).toBeVisible()
  await expect(page.locator('a[href$="example.csv"]')).toBeVisible()
  await expect(page.locator('a[href$="example.xml"]')).toBeVisible()
  await expect(page.getByTestId("user-import-results")).not.toBeVisible()
})

When("I select a unique user import fixture {string}", async ({ page }, kind: string) => {
  const username = `qaimport${Date.now()}${Math.random().toString(36).slice(2, 7)}`
  const fixture = { username, ids: new Set<number>() }
  userImportFixtures.set(page, fixture)
  page.on("response", async (response) => {
    if (!response.url().includes("/admin/user-import-process") || !response.ok()) return
    const data = await response.json().catch(() => null)
    for (const row of data?.job?.results || []) {
      if (row.username === username && Number.isInteger(row.userId) && row.userId > 0) fixture.ids.add(row.userId)
    }
  })
  const format = kind === "xml" ? "xml" : "csv"
  await page.locator(`input[name="file_type"][value="${format}"]`).check()
  await page.locator('input[name="sendMail"][value="0"]').check()
  await page.locator('input[name="check_unique_email"]').check()
  let content = `LastName,FirstName,Email,UserName,Status,Active\nImport,QA,${username}@example.org,${username},user,1\n`
  if (kind === "duplicate") content += `Import,QA,${username}@example.org,${username},user,1\n`
  if (kind === "resume") {
    await page.locator('input[name="resume_import"]').check()
    content = `LastName,FirstName,Email,UserName,Status,Active\n${"Invalid,,invalid,invalid,user,1\n".repeat(50)}${content.split("\n")[1]}\n`
  }
  if (kind === "xml") {
    content = `<Contacts><Contact><LastName>Import</LastName><FirstName>QA</FirstName><Email>${username}@example.org</Email><UserName>${username}</UserName><Status>user</Status></Contact></Contacts>`
  }
  await page.locator('input[name="import_file"]').setInputFiles({
    name: `${username}.${format}`,
    mimeType: format === "xml" ? "text/xml" : "text/csv",
    buffer: Buffer.from(content),
  })
})

When("I submit the user import fixture", async ({ page }) => {
  await page.locator('[name="import_users"]').click()
})

Then("the user import has completed with {int} created account", async ({ page }, count: number) => {
  await expect(page.getByTestId("user-import-complete")).toBeVisible({ timeout: 60000 })
  const response = await page.request.get("/admin/user-import-data")
  expect(response.ok()).toBeTruthy()
  const data = await response.json()
  expect(data.job.created).toBe(count)
  expect(data.job.complete).toBe(true)
  const panel = page.getByTestId("user-import-results")
  await expect(panel).toBeVisible()
  const hasIssues = data.job.results.some((row: { status: string }) => row.status !== "success")
  await expect(panel).toHaveAttribute("data-state", hasIssues ? "issues" : "completed")
  await expect(page.getByTestId("user-import-progress")).toHaveText(`${data.job.total} / ${data.job.total}`)
  await expect(page.locator('[name="import_results_close"]')).toBeEnabled()
  if (!hasIssues) {
    await page.getByTestId("user-import-details").click()
  }
  await expect(panel.locator("table")).toBeVisible()
  const fixture = userImportFixtures.get(page)
  for (const row of data.job.results) {
    if (fixture && row.username === fixture.username && Number.isInteger(row.userId) && row.userId > 0)
      fixture.ids.add(row.userId)
  }
})

Then("the user import shows a rejected record", async ({ page }) => {
  const data = await (await page.request.get("/admin/user-import-data")).json()
  expect(data.job.results.some((row: { status: string }) => row.status === "error")).toBeTruthy()
  await expect(page.getByTestId("user-import-errors")).toHaveText("1")
  await expect(page.getByTestId("user-import-results")).toHaveAttribute("data-state", "issues")
})

When("I pause the user import after the first batch", async ({ page }) => {
  await expect(page.getByTestId("user-import-progress")).toHaveText("50 / 51", { timeout: 60000 })
  await expect(page.locator('[name="import_results_close"]')).toBeDisabled()
  await page.keyboard.press("Escape")
  await expect(page.getByTestId("user-import-results")).toBeVisible()
  await page.locator('[name="import_pause"]').click()
  await expect(page.getByTestId("user-import-results")).toHaveAttribute("data-state", "paused")
})

When("I reload and continue the user import", async ({ page }) => {
  const data = await (await page.request.get("/admin/user-import-data")).json()
  const origin = new URL(page.url()).origin
  const pendingDismissal = await page.request.post("/admin/user-import-dismiss", {
    form: { jobId: data.job.id },
    headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
  })
  expect(pendingDismissal.status()).toBe(409)
  await page.locator('[name="import_results_close"]').click()
  await expect(page.getByTestId("user-import-results")).not.toBeVisible()
  await page.reload()
  await expect(page.getByTestId("user-import-results")).not.toBeVisible()
  await page.locator('[name="import_results"]').click()
  await expect(page.getByTestId("user-import-progress")).toHaveText("50 / 51")
  await expect(page.getByTestId("user-import-results")).toHaveAttribute("data-state", "paused")
  await page.locator('[name="import_continue"]').click()
})

When("I cancel the pending user import", async ({ page }) => {
  await page.locator('[name="import_cancel"]').click()

  const dialog = page.locator(".p-confirmdialog, [role='alertdialog']")
  const accept = dialog.getByRole("button", { name: /^(Yes|Oui)$/i })

  await expect(accept).toBeVisible({ timeout: 10000 })
  await accept.click()
})

Then("no user import remains pending", async ({ page }) => {
  await expect(page.locator('[name="import_continue"]')).toHaveCount(0)
  await expect(page.getByTestId("user-import-results")).toHaveAttribute("data-state", "cancelled")
  const data = await (await page.request.get("/admin/user-import-data")).json()
  expect(data.job.cancelled).toBe(true)
  expect(data.job.created).toBe(0)
})

Then("the user import results are cleared when closed", async ({ page }) => {
  const panel = page.getByTestId("user-import-results")
  const data = await (await page.request.get("/admin/user-import-data")).json()
  expect(data.job.complete).toBe(true)
  const origin = new URL(page.url()).origin
  const stale = await page.request.post("/admin/user-import-dismiss", {
    form: { jobId: "stale-job" },
    headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
  })
  expect(stale.status()).toBe(409)
  await page.locator('[name="import_results_close"]').click()
  await expect(panel).not.toBeVisible()
  await expect(page.locator('[name="import_results"]')).toHaveCount(0)
  await expect(page.locator('input[name="import_file"]')).toBeEnabled()
  const response = await page.request.get("/admin/user-import-data")
  expect(response.ok()).toBeTruthy()
  expect((await response.json()).job).toBeNull()
  await page.reload()
  await expect(page.locator('input[name="import_file"]')).toBeEnabled()
  await expect(page.locator('[name="import_results"]')).toHaveCount(0)
  await expect(panel).not.toBeVisible()
})

Then("the administrative user import API denies access", async ({ page }) => {
  const response = await page.request.get("/admin/user-import-data", { maxRedirects: 0 })
  expect([302, 303, 401, 403]).toContain(response.status())
  const origin = new URL(page.url()).origin
  const dismissal = await page.request.post("/admin/user-import-dismiss", {
    form: { jobId: "unauthorized-job" },
    headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
    maxRedirects: 0,
  })
  expect([302, 303, 401, 403]).toContain(dismissal.status())
})

After({ tags: "@admin-user-import" }, async ({ page }) => {
  const fixture = userImportFixtures.get(page)
  if (!fixture) return
  // Only remove accounts whose unique test login and ID were returned by this import.
  const origin = new URL(page.url()).origin
  const response = await page.request.get("/admin/user-import-data")
  if (response.ok()) {
    const data = await response.json()
    for (const row of data.job?.results || []) {
      if (row.username === fixture.username && Number.isInteger(row.userId) && row.userId > 0)
        fixture.ids.add(row.userId)
    }
    if (data.job && data.job.filename.startsWith(`${fixture.username}.`) && !data.job.complete) {
      const cancel = await page.request.post("/admin/user-import-cancel", {
        form: { jobId: data.job.id, cursor: String(data.job.cursor) },
        headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
      })
      expect(cancel.ok()).toBeTruthy()
    }
  }
  for (const id of fixture.ids) {
    const removal = await page.request.post("/admin/user-list-action", {
      form: { action: "destroy", user_id: String(id) },
      headers: { Origin: origin, "Sec-Fetch-Site": "same-origin" },
    })
    expect(removal.ok()).toBeTruthy()
    expect((await removal.json()).success).toBe(true)
  }
})

// Course export is read-only; select an existing scoped option without creating or deleting courses.
When("I select one available course for export", async ({ page }) => {
  const response = await page.request.get("/admin/course-export-data")
  expect(response.ok()).toBe(true)
  const { courses } = await response.json()
  expect(courses.length).toBeGreaterThan(0)
  const course = courses[0]
  await page.locator('input[name="select_type"][value="selected"]').check()
  const button = page.locator('button[name="export_courses"]')
  await expect(button).toBeDisabled()
  const trigger = page
    .locator("#course_code")
    .locator("xpath=ancestor-or-self::*[contains(concat(' ', normalize-space(@class), ' '), ' p-multiselect ')][1]")
  await trigger.click({ force: true })
  await page.locator(".p-multiselect-overlay").getByText(course.label, { exact: true }).click()
  await page.keyboard.press("Escape")
  await expect(button).toBeEnabled()
  selectedCourseExportCodes.set(page, course.label.slice(course.label.lastIndexOf(" (") + 2, -1))
})

const selectedCourseExportCodes = new WeakMap<Page, string>()

When("I export courses and verify the {string} file", async ({ page }, format: string) => {
  const button = page.locator('button[name="export_courses"]')
  await page.locator(`input[name="file_type"][value="${format}"]`).check()
  await expect(button).toBeEnabled()
  const [download] = await Promise.all([page.waitForEvent("download"), button.click()])
  expect(download.suggestedFilename()).toMatch(new RegExp(`^export_courses_list_.*\\.${format}$`))
  const content = fs.readFileSync(await download.path())
  expect(content.length).toBeGreaterThan(0)
  if (format === "xlsx") {
    expect(content.subarray(0, 2).toString()).toBe("PK")
    expect(content.includes(Buffer.from("xl/workbook.xml"))).toBe(true)
  } else if (format === "csv") {
    expect(content.toString("utf8").split(/\r?\n/, 1)[0]).toBe(
      "Code,Title,CourseCategory,CourseCategoryName,Teacher,Language,Users,OtherTeachers",
    )
  } else {
    const result = await page.evaluate((text) => {
      const xml = new DOMParser().parseFromString(text, "application/xml")
      return {
        error: Boolean(xml.querySelector("parsererror")),
        root: xml.documentElement.tagName,
        codes: Array.from(xml.querySelectorAll("courses > item > code")).map((item) => item.textContent),
      }
    }, content.toString("utf8"))
    expect(result.error).toBe(false)
    expect(result.root).toBe("courses")
    expect(result.codes).toEqual([selectedCourseExportCodes.get(page)])
  }
  await download.delete()
})

Then("invalid course export requests should be rejected", async ({ page }) => {
  for (const [form, status] of [
    [{ format: "invalid", scope: "all", courseIds: "[]" }, 400],
    [{ format: "csv", scope: "invalid", courseIds: "[]" }, 400],
    [{ format: "csv", scope: "selected", courseIds: "[]" }, 400],
    [{ format: "csv", scope: "selected", courseIds: '{"0":1}' }, 400],
    [{ format: "csv", scope: "selected", courseIds: "[0]" }, 400],
    [{ format: "csv", scope: "all", courseIds: "[1]" }, 400],
    [{ format: "csv", scope: "selected", courseIds: "[2147483647]" }, 404],
  ] as const) {
    const response = await page.request.post("/admin/course-export-data", {
      form,
      headers: { "Sec-Fetch-Site": "same-origin" },
      maxRedirects: 0,
    })
    expect(response.status()).toBe(status)
    expect(response.headers()["content-disposition"]).toBeUndefined()
  }
  const crossSite = await page.request.post("/admin/course-export-data", {
    form: { format: "csv", scope: "all", courseIds: "[]" },
    // The request is rejected before authentication: only a JSON caller gets the 403 itself,
    // a page request is redirected to the login form.
    headers: { Accept: "application/json", "Sec-Fetch-Site": "cross-site", Origin: "https://other.example.org" },
    maxRedirects: 0,
  })
  expect(crossSite.status()).toBe(403)
})

Then("the course export endpoints should deny access", async ({ page }) => {
  for (const method of ["GET", "POST"] as const) {
    const response = await page.request.fetch("/admin/course-export-data", {
      method,
      maxRedirects: 0,
      ...(method === "POST"
        ? {
            form: { format: "csv", scope: "all", courseIds: "[]" },
            headers: { "Sec-Fetch-Site": "same-origin" },
          }
        : {}),
    })
    expect([302, 303, 401, 403]).toContain(response.status())
    expect(response.headers()["content-disposition"]).toBeUndefined()
  }
})

// For the signed links of notification messages, which must work without a session: the href is read
// from the open message, then the cookies are dropped before following it. The path is kept and the
// host is not, since the message is written with the portal's configured URL.
When(/^(?:|I )log out and open the link "([^"]*)" shown on the page$/, async ({ page }, fragment: string) => {
  const href = await page.locator(`a[href*="${fragment}"]`).first().getAttribute("href")
  const url = new URL(href as string, page.url())
  await page.context().clearCookies()
  await page.goto(`${url.pathname}${url.search}`)
})

When("I open the social group I just created", async ({ page }) => {
  await gotoReliably(page, `/resources/usergroups/show/${lastCreatedGroupId}`)
})

// A group with several pages of members needs dozens of accounts: only the answers of the API are simulated here,
// SocialGroupMembersApiTest checks the real pages.
Given("the social group I just created has {int} simulated members", async ({ page }, total: number) => {
  await page.context().route(`**/api/usergroups/${lastCreatedGroupId}/members*`, async (route) => {
    const query = new URL(route.request().url()).searchParams
    const size = Number(query.get("itemsPerPage"))
    const first = (Number(query.get("page")) - 1) * size
    const members = Array.from({ length: total }, (_, index) => ({
      id: 9332000 + index,
      username: `member-${index + 1}.`,
      relationType: 2,
    }))
    await route.fulfill({
      status: 200,
      contentType: "application/ld+json",
      body: JSON.stringify({ "hydra:member": members.slice(first, first + size), "hydra:totalItems": total }),
    })
  })
})

When("I open the waiting list of the social group I just created", async ({ page }) => {
  await gotoReliably(page, `/resources/usergroups/show/${lastCreatedGroupId}/waiting-list`)
})

// Social groups have no delete button of their own: call the administration's route, from the page so that the
// session and its origin apply.
Then("I delete the social group I just created", async ({ page }) => {
  const status = await page.evaluate(
    async (id) => (await fetch(`/admin/usergroups-data/${id}`, { method: "DELETE" })).status,
    lastCreatedGroupId,
  )
  expect(status).toBe(200)
})
