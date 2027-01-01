---
name: add-feature-test
description: >
  Given a plain-language description of an EXISTING Chamilo feature (a tool, a
  form, an admin page — anything reachable in the running app), locate its
  current implementation (legacy PHP or Vue SPA), explore the live rendered UI
  to confirm real selectors/behavior, and author a complete, non-duplicating
  Playwright/Gherkin test suite for it in tests/playwright/features/. Use when
  the user describes a feature and asks for test coverage, wants to "add
  tests for X", asks to confirm a feature "keeps working", or runs
  /add-feature-test. Also read it before running or debugging the Playwright
  tests, or changing a `.feature` or step file: its reference section covers
  the commands, the SpecialCase files and the timing traps.
---

# Add Feature Test

Turn a plain-language feature description into a Playwright/Gherkin test suite
that actually reflects the live application — not assumptions from reading
source code alone. Static code reading gets selectors, field names, dialog
types, and even which page is actually live wrong often enough that every one
of those claims must be confirmed against a running instance before it goes
into a test.

Scope, per the user's own framing: **wide-ranging, not exhaustive.** Cover the
feature's real create/read/update/delete flows and role-based access variants
that a normal user would actually hit. Do not chase combinatorial platform-
setting states or contrived edge cases nobody would realistically trigger.

---

## Step 0 — Get the feature description straight

If the description could point at more than one page (a feature that exists
both as a legacy tool and a parallel/newer Vue equivalent, or a name that's
ambiguous inside Chamilo's domain), ask which one before doing any real work.
Otherwise proceed — most descriptions ("the Agenda tool", "creating a session",
"the document manager") are unambiguous enough to just go find.

## Step 1 — Locate the current implementation

Search BOTH possible homes — this codebase is mid-migration and a feature can
live in either, or have moved without every caller being updated:

- Legacy PHP: `public/main/<domain>/*.php`, `public/main/inc/lib/*.lib.php` for
  the form-building logic.
- Vue SPA: `assets/vue/views/<domain>/*.vue`, `assets/vue/router/<domain>.js`.

If both exist, determine which is actually **reachable** in the live app —
course-tool links and admin-panel entries have been silently repointed to a
new Vue route while the old URL still technically loads (`toolAnnouncement`'s
announcement tool is exactly this: direct URL still hits the legacy page, but
the course-tool link now goes to `/resources/announcement/:id`). Don't assume;
check `src/CoreBundle/Tool/*.php` / grep the link's actual `href`/route target.

If the legacy page is now a dead stub (`header('Location: ...'); exit;` or
similar), this is a **fresh-scenario** case, not a port — write scenarios
against the current Vue page's real intent, not the old page's old flow.
`class.feature`'s rewrite of the dead `usergroups.php` → `UsergroupList.vue`
and `toolDocument.feature`'s full rewrite against the Vue Document tool are
the reference examples for this.

## Step 2 — Check for existing coverage (don't duplicate)

1. `tests/playwright/features/*.feature` — if a file for this feature
   **already exists**, this is an EXTEND task: read it fully, understand what
   it already covers, and only add what's missing (new scenarios, new roles,
   edge cases) rather than starting over or duplicating scenarios.
2. The deleted Behat suite — the files are in git history
   (`git show 98c77757ea6:tests/behat/features/<name>.feature`;
   `git ls-tree -r --name-only 98c77757ea6 tests/behat` for the list, 84 files
   at that commit). If a
   same-topic file existed there, it's a **hint** of intended scenarios (what
   create/edit/delete flows the original author thought mattered) — never a
   source of truth for selectors. Every field name, button label, and dialog
   type it assumes must still be verified live in Step 4; those files rotted
   constantly (name→title renames, dead pages, changed widgets, typo'd step
   phrases that never even matched in the original suite).
3. If genuinely new (nothing in either place — e.g. a feature added since
   then), design scenarios from the mandatory
   rule (see "Reference" below): cover create/read/update/delete at
   minimum; run the full scenario set once per role if the page is reachable
   by more than one role; add an explicit access-denied scenario for
   role-restricted pages.

## Step 3 — Get a safe place to test

Prefer a disposable, dedicated fresh install where creating/deleting data
freely is fine — ask the user if one exists for this repo (one may already be
set up as a separate vhost/DB pointed at this exact worktree). Confirm:

- It's actually serving **this worktree's** code, not a shared box serving a
  different branch. A vhost `DocumentRoot` edit alone is not enough — the web
  server process must also be reloaded to pick it up. Verify with a plain
  marker file (`echo x > public/marker.txt && curl .../marker.txt`) before
  trusting ANY test result against it — a stale-server false-positive/negative
  wastes the rest of the session's work.
- The one-time seed sequence has run if the feature needs course context
  (`package.json`'s `test:playwright:seed` → `:seed-course` →
  `:seed-private-course` → `:seed-settings`, in that order — creates the test
  users, the `TEMP`/`TEMPPRIVATE` courses most course-tool features assume
  exist, and the settings some scenarios assume are enabled).

If no such environment is available and only a shared/production-like box
exists, get explicit confirmation before creating or deleting ANY data there,
and prefer read-only verification (log in, look, don't submit forms) until
that's granted.

## Step 4 — Explore the live UI (this is the core of the skill)

Log in as the relevant role(s) and physically use the feature. For anything
non-trivial (a form with more than plain text inputs, any delete/confirm
action, any grid), don't just eyeball it in a browser — write a short,
disposable Node script using the already-installed `playwright` package to
log in, navigate, and dump the actual DOM: field `id`/`name` attributes,
button structure and `title`/`aria-label`, dialog markup, icon classes. This
is dramatically faster and more reliable than reading PHP/Vue source and
guessing what renders — this migration's own history is full of cases where
the source *looked* like it would produce one thing and the live DOM showed
another (QuickForm's `id` prefixing by form name while `name` stays
unprefixed; a "Save" button that's actually a disabled TinyMCE toolbar
button sharing the same accessible name; an icon-only button whose only
identifier is a `title` attribute; a jqGrid "select all" checkbox that
visually toggles but does nothing if data rows haven't loaded yet).

Specifically confirm, don't assume:
- **Form fields**: plain input, or one of the richer widgets below?
- **Multi-value fields**: a plain `<select>`, an AJAX/Select2 search
  (`FormValidator::addSelectAjax`), or a dual-listbox multiselect
  (`FormValidator::addMultiSelect` — two `<select>`s, left = available,
  right = `<name>_to` = actually submitted, empty until JS moves an option
  across)?
- **Rich text fields**: legacy pages use TinyMCE via
  `window.setContentFromEditor(id, content)`; Vue pages use `BaseTinyEditor`
  (`@tinymce/tinymce-vue`) which needs a `change` event fired after
  `setContent()` to reach `v-model`. Different steps in
  `tests/playwright/steps/common.steps.ts` handle each — check which applies.
- **Date/time pickers**: PrimeVue's `<Calendar>`/`<DatePicker>`
  (`BaseCalendar.vue`) is genuinely `readonly` — no keyboard entry works at
  all, and its time picker is increment/decrement buttons only, impractical
  to drive to an exact value. If the field already defaults to a sane
  current value when opened, prefer relying on that default over trying to
  set an exact one.
- **Delete/destructive confirmation** — there are at least four distinct
  mechanisms in this codebase; identify which one before writing the step:
  native browser `confirm()`, SweetAlert2, a PrimeVue `ConfirmDialog` (labels
  vary — "Yes"/"No", "Confirm"/plain button text — read the actual rendered
  buttons), or jqGrid's own built-in del dialog (its buttons are
  `<a role="button" class="fm-button">`, not real `<button>` elements).
- **Row actions on a table with other pre-existing data**: never blind
  `.first()` a delete/edit icon unless the page is guaranteed to start with
  zero rows. Scope by the row's own identifying text.

Clean up any data created purely for this exploration before moving to Step 6.

## Step 5 — Known landmines (read before writing new steps)

Read `resolveField()` and `pressButton()` in `tests/playwright/steps/common.steps.ts`
first — most field/button interactions are already covered by their id → name
→ label/role → text cascades, including hard-won fixes for: PrimeVue
icon+label buttons breaking exact accessible-name matching, TinyMCE toolbar
buttons sharing a label with the real submit button, jqGrid's `fm-button`
dialogs, and app-shell chrome (e.g. a sidebar toggle) coincidentally sharing a
button's label. Only add a new step when the interaction genuinely isn't
covered — and when you do, document *why* with the same rationale-comment
convention already used throughout that file (what was tried, what broke,
what the live DOM actually showed), not just what the code does.

Other recurring traps to actively check for:
- **Never hardcode a numeric database ID** unless it's backed by a dedicated,
  ordered, one-time seed step (this repo's `TEMP` course = cid 3,
  `TEMPPRIVATE`, the seeded test users). Anything else — a just-created
  group, attendance, document — capture the real ID dynamically (from a
  redirect URL or a lookup endpoint) and remember it for later steps, the
  same way already done for socialGroup's group id / toolAttendance's
  attendance id.
- **Transient toasts are not a valid assertion target.** A flash/toast can
  legitimately not be in the DOM by the time an assertion polls, even when
  the underlying action succeeded. Assert a durable signal instead: a URL
  change, an inline alert with its own dismiss button, page content that only
  renders once the action truly landed.
- **"wait for the page to be loaded" is a no-op for dialog-based SPA actions**
  where nothing navigates (most Vue create/edit/delete dialogs). Chaining
  several such actions back-to-back needs a durable "should not see X"
  between them, not a blind wait — otherwise the next lookup can race the
  previous action's still-in-flight refetch.
- **jqGrid's "select all" needs real data rows loaded first** — clicking the
  header checkbox before the grid's own AJAX data call has rendered any rows
  toggles the checkbox's own visual state but selects nothing.
- **`name` → `title` field-rename drift** recurs across pages migrated from
  1.11.x — if a field name taken from an older test doesn't resolve, check for
  this exact rename before assuming something else changed.
- **Cross-file test interference on shared fixtures.** Any feature touching
  the shared `TEMP` course (cid=3) runs in the same database as every OTHER
  feature file also touching it, one after the other in alphabetical order —
  don't assume exclusive access to that course's data. Leave it as you found
  it, and if another file may already have removed what a cleanup/delete step
  of yours targets, make the step tolerate it rather than hard-failing.

## Step 6 — Write the feature file

- Path: `tests/playwright/features/<name>.feature`, or under a domain
  subfolder (e.g. `admin/`) where one already exists for that area; keep the
  name the old Behat file used if a same-topic one existed.
- Start with a header comment documenting what was actually verified live vs.
  assumed, and any real drift found from the old Behat scenario (if any) — this
  is a load-bearing convention in every existing file in this directory, not
  decoration. A future reader (including a future you) needs to know *why*
  a selector/assertion is what it is, not just what it is.
- Reuse existing steps wherever the interaction pattern already exists; only
  extend `common.steps.ts` for genuinely new patterns (Step 5).
- Structure scenarios per Step 2's coverage rule: create/read/update/delete at
  minimum, once per accessible role, plus an access-denied check for
  restricted pages. Skip anything that isn't a real, likely user path.
- If a Vue form field is missing a `name` attribute (breaks the id→name→label
  cascade and violates the mandatory rule below), add the
  attribute directly — a small, safe, real fix, not a workaround.

## Step 7 — Verify against the live instance

- Regenerate after every `.feature`/step change:
  `node_modules/.bin/bddgen --config=tests/playwright/playwright.config.ts`
- Run just the new feature file, not the full suite, unless the user asks for
  a broader regression: full-suite runs are expensive and add little once the
  targeted file is green.
- Root-cause real failures from actual evidence (DOM dump, network trace) —
  never guess-and-retry blindly. If a fix touches shared step code
  (`resolveField()`/`pressButton()`/etc.), re-run at least one other
  already-passing feature file afterward to confirm no regression, since
  those helpers are used everywhere.
- Clean up any test data left over from verification runs (the dev instance
  persists across sessions) before finishing.

## Step 8 — Report

Summarize: scenarios added (and to which file — new or extended), any real
product bugs found and fixed along the way (call these out explicitly,
they're often more valuable than the tests themselves), local verification
results, and — always — that **local verification against a reused dev
instance is not the same guarantee as a fresh CI run.** A dev instance
accumulates state (course subscriptions, leftover rows, prior test runs) that
a genuinely fresh install never has, so a fix confirmed only locally can still
be environment-specific and fail in CI. Say so
plainly rather than implying local == done; the next CI run is the actual
verification for anything state-sensitive.

---

## Reference — the Playwright suite

The browser-driven test suite uses **Playwright** with `playwright-bdd`, so `.feature` files stay plain Gherkin — only the step definitions are TypeScript. This is the only browser-driven suite: all new coverage goes here.

- Feature files: `tests/playwright/features/*.feature` (organised by domain where it matters, e.g. `admin/`).
- Step definitions: `tests/playwright/steps/common.steps.ts` for the steps that several features share, and `tests/playwright/steps/<feature>.steps.ts` for the steps of a single feature. All the files are loaded, so a step must be defined only once.
- Config: `tests/playwright/playwright.config.ts`.

Run the main suite (excludes the install/seed scenarios below, and every SpecialCase — see below):
```bash
yarn test:playwright
```

**The main suite is serial** (`workers: 1`): its files share fixtures, so their alphabetical order matters. CI cuts it into three jobs, each with its own Chamilo: `temp`, `rest-1` and `rest-2`. **A new feature file that uses the `TEMP` course (or `cid=3`) must be added to `temp` in `tests/playwright/ci-partitions.json`**, otherwise the `rest-*` jobs refuse to run. Any other file needs no entry. To check it: `node tests/playwright/scripts/run-partition.mjs rest-1 --files`.

**SpecialCase files** (`specialCase1PlatformSettings.feature`, `specialCase1Sessions.feature`, `specialCase2Registration.feature`, `specialCase2TeacherTools.feature`, `specialCase2TutorWorkflow.feature`, and any future `specialCaseN*.feature`) each derive from a real customer project and run **separately and single-threaded**, deliberately excluded from the command above. Every such file carries TWO tags: a file-specific one (`@specialcase1`, `@specialcase2`, ...) and the umbrella `@specialcases` — the main suite's own `--grep-invert` excludes the umbrella tag, so adding `specialCase3*.feature` later needs no change to that exclusion, just the same two tags on the new file(s). Run the whole SpecialCase chain together:
```bash
yarn test:playwright:specialcases
```
Or just one group, for targeted local work (`:specialcase1`, `:specialcase2`, same pattern for a future `:specialcaseN`):
```bash
yarn test:playwright:specialcase2
```
Why they can't be in the main suite: within a group, a later file depends on state an earlier one creates (`specialCase1Sessions` needs the session extra fields and platform setting `specialCase1PlatformSettings` creates; `specialCase2TeacherTools`/`specialCase2TutorWorkflow` need the `parkur01` account `specialCase2Registration` creates) — only `--workers=1` plus `fullyParallel: false` (plain alphabetical file-path sort) guarantees that ordering, both within a group and across groups (`specialCase1*` sorts before `specialCase2*`, and so on). `specialCase1PlatformSettings` also mutates ~100 platform settings, several of them globally UI-visible on every page (a cookie banner that intercepts clicks, header changes), which would corrupt the files that run after it. And every scenario across these files is `@long-scenario` (15-minute budget), which would make the main suite much longer.

**Shared-fixture teardown ownership**: when a fixture is created in one SpecialCase file and used by another (e.g. `parkur01`, created in `specialCase2Registration.feature`, used by both `specialCase2TutorWorkflow.feature` and `specialCase2TeacherTools.feature`), its final teardown must live in whichever file **actually runs last** — i.e. sorts last alphabetically among every file that touches it — never whichever file is last in the scenario's own narrative. Confirmed live the hard way: placing `parkur01`'s deletion in `specialCase2TeacherTools.feature` (the last file to narratively use the account) broke `specialCase2TutorWorkflow.feature` the moment it ran afterward, because `"TutorWorkflow"` sorts after `"TeacherTools"` alphabetically and found the account already gone.

**Soft-delete vs. permanent delete, in a SpecialCase's own teardown**: the admin user list's plain "Delete" action only soft-deletes — the username/email stays permanently reserved (`USER_SOFT_DELETED = -2`; see "Doctrine / DQL gotchas" in `AGENTS.md`), so a teardown that only does this cannot be safely re-run against the same database (only ever an issue outside CI, e.g. repeated local dev runs against one shared box — a fresh CI database never collides). A SpecialCase teardown scenario that creates its own throwaway accounts should instead use the "Deleted users" tab (`/admin/user-list?view=deleted&keyword=...`) and its real "Delete permanently" action, so the account can be recreated identically on a later run.

CI runs the whole SpecialCase chain (`yarn test:playwright:specialcases`) in its own job, in **parallel** with the three jobs of the main suite (not sequentially after them) — see `.github/workflows/playwright.yml`'s own top-of-file comment and the shared provisioning composite action at `.github/actions/setup-chamilo-playwright/action.yml` for the reasoning (wall-clock time ≈ max(batches) instead of their sum, and full environment isolation since each job installs its own fresh Chamilo). Adding a `specialCase3*.feature` group needs no workflow change at all, only the two tags above and a `:specialcase3` package.json script for local targeted runs.

Run/debug interactively:
```bash
yarn test:playwright:ui
```

One-time environment setup, in this order, before any course-tool feature will pass (creates the fixed test users and the `TEMP`/`TEMPPRIVATE` courses most scenarios assume exist):
```bash
yarn test:playwright:seed                 # test users
yarn test:playwright:seed-course          # TEMP course
yarn test:playwright:seed-private-course  # TEMPPRIVATE course
yarn test:playwright:seed-settings        # settings some scenarios assume are enabled
```
The web installer itself is also covered (`yarn test:playwright:install`) — it's destructive (recreates the DB) and CI-only; never run it against a real environment.

**Compiled specs:** Playwright runs the specs that `bddgen` compiles from the `.feature` files into `tests/playwright/.features-gen/`. That directory is a build output: git ignores it, and every `yarn test:playwright*` script runs `bddgen` first. When you call `playwright test` directly (one file, a `--grep`), regenerate first, or the run uses specs from the previous `.feature` and step files:
```bash
node_modules/.bin/bddgen --config=tests/playwright/playwright.config.ts
```

**When to write Playwright tests — mandatory rule:**
Every new feature and every new interface added to an existing feature **must** be accompanied by a `.feature` file (or additions to an existing one) that covers all user interactions: create, read, edit, and delete at minimum. The `add-feature-test` skill (`/add-feature-test`) automates this — it explores the live UI to confirm real selectors before writing steps, since static code reading gets them wrong often enough to matter.

- Place feature files in `tests/playwright/features/`, using a domain subfolder (e.g. `admin/`) where one already exists for that area.
- Form inputs in Vue dialogs/forms **must** have a `name` attribute so steps can target them by name.
- If an entity or page is accessible to more than one role, **run all scenarios once per role that has access**. Do not test only as admin if other roles can also interact with the feature. For access-restricted pages (e.g. admin-only), add a scenario verifying that non-privileged roles are denied access (redirected or do not see the management UI).
- Login steps available: `I am a platform administrator` (admin), `I am a teacher` (mmosquera), `I am a student` (acostea), `I am an HR manager` (ptook), `I am a student boss` (abaggins), `I am an invitee` (bproudfoot), `I am logged as "<username>"` (any other account, e.g. one just created in the scenario), `I am not logged` (explicit logout). Add a new named step to `common.steps.ts` whenever a test user with non-standard credentials is needed.
- Each feature file must be self-contained: it creates all data it needs and deletes it at the end, leaving the database in the same state it found it — except the shared, one-time fixtures above (test users, `TEMP`/`TEMPPRIVATE` courses), which are meant to persist for the whole suite.
- **Two SPA-timing traps that look identical to generic flakiness but have a definite root cause** — confirmed via `trace.zip`'s network log (not guessed), while stabilizing `createUser.feature`'s edit scenarios:
  1. **Clicking into a client-side route change (`router.push`/`<router-link>`) never fires a real navigation event.** `"wait ... for the page to be loaded"` (`page.waitForLoadState("domcontentloaded"/"networkidle")`) resolves immediately regardless of whether the SPA has actually swapped routes — a script that clicks an edit-row icon then immediately checks `page.url()` after that wait can still show the OLD page's URL. Worse, if the old and new page happen to share a field `name` (e.g. a list page's own "Advanced search" filter having the same `name="email"` as the destination edit form), the next `"I fill in ..."` step silently fills the WRONG page's field instead of erroring. Fix: wait for an element unique to the destination page instead — `"I wait up to N seconds for the element {string} to appear"` with a selector/text only the target page has.
  2. **A component whose `onMounted` async-fetches existing data (any edit form) has a fill-before-load race.** The static template (headings, labels) renders immediately on mount, before the fetch resolves; if a test fills a field in that window, the fetch's `.then()` handler overwrites the typed value with the loaded one moments later, and the eventual save submits the ORIGINAL data — no error, because nothing was actually wrong with it. Symptom: a "wrong value should be rejected" scenario times out waiting for a validation message that never appears, because the request that went out was valid. Confirmed by inspecting the actual submitted `multipart/form-data` in the trace's network log, not by re-reading the frontend code. Fix: assert the field already holds its expected LOADED value (`"the field {string} should have value {string}"`) before overwriting it — this doubles as proof the load finished.

**No Behat.** Do not add Behat scenarios or restore `tests/behat/`.

The old scenarios remain in git history and are still useful when writing new coverage for an area Behat once covered: `git show 98c77757ea6:tests/behat/features/<name>.feature`, or `git ls-tree -r --name-only 98c77757ea6 tests/behat` for the full list (84 files at that commit). Treat anything found there as a **hint** of intended scenarios — never as a source of truth for selectors, since field names, button labels and dialog types have all rotted since. Verify everything against the live app.
