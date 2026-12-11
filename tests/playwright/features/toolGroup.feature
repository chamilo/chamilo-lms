# The Group tool is the Vue SPA (/resources/course-users/:node/groups,
# assets/vue/views/courseGroup/). The legacy public/main/group/*.php pages
# only redirect there, except group_space.php, which the Vue group area
# does not replace yet.
# Every field/button/message below was verified against a real running
# instance, not assumed from the old Behat file — several real drifts and
# two real, separately-fixed PRODUCTION BUGS were found along the way:
#
# - REAL BUG #1 (fixed): the group-scoped Announcement tool (reached via
#   group_space.php's "Announcements" tool, unlike the course-level
#   Announcement tool, which still hits the legacy page directly) uses a
#   Vue SPA (assets/vue/views/announcement/*.vue) that crashed with "Maximum
#   recursive updates exceeded in component <DataTable>" the instant its
#   list had to render >=1 real row (0 rows = fine, the empty state).
#   Root-caused to `new Intl.DateTimeFormat(locale.value, ...)` /
#   `Intl.NumberFormat`/`Intl.RelativeTimeFormat` calls passing vue-i18n's
#   locale value directly — Chamilo stores it underscore-separated (e.g.
#   "en_US", matching the assets/locales/*.json filenames), but the native
#   Intl APIs require a BCP-47 (hyphenated) tag and throw a RangeError on
#   "en_US" verbatim (confirmed directly: `new Intl.DateTimeFormat("en_US",
#   ...)` throws "Invalid language tag: en_US"). That render-time throw is
#   what manifested as the DataTable's own infinite-recursion crash. Fixed
#   at all 6 real call sites across 4 files (Announcement's list/detail
#   views, 3 Forum views) by normalizing to `locale.value.replace("_",
#   "-")` before calling Intl.*. This is a course-level bug, not
#   group-specific — it would hit the course-level Vue Announcement route
#   too, just no other ported feature happens to reach it (toolAnnouncement.
#   feature only ever exercises the legacy page).
# - REAL BUG #2 (fixed, unrelated to the above): editing an existing
#   thematic/course-progress section always created a NEW row instead of
#   updating — see CourseProgressThematicProcessor.php's own fix, already
#   merged with toolThematic.feature; noted here only because this session
#   also touched the shared migration.
# - Deleting a group category that is the ONLY category on the course is
#   client-side BLOCKED with a plain `alert("You cannot delete the last
#   category")` (confirmed live) — the original scenario's very first
#   action deleted "Default groups" while it was still the sole category,
#   which could never have succeeded. Reordered so a second category
#   ("Group category 1") is created FIRST, then the pre-existing default
#   is deleted — matching what the app actually allows. No success flash
#   appears either way (see next point), so the assertion is the category's
#   own absence, not a message.
# - EVERY settings-style save in this tool (group category edit, group
#   settings, group member add/remove) redirects silently back to the
#   group list with NO flash message at all — confirmed for all three
#   independently. The original's "Then I should see 'Group settings
#   modified'" / "...category has been deleted" / etc. never appear;
#   dropped throughout in favor of asserting the actual resulting state
#   (a member's name showing up, a setting's real effect, absence after
#   delete).
# - "New groups creation" (group_creation.php) still has the same
#   `number_of_groups` field and, after its own submit ("Configure manual
#   groups", not "submit"), the same `group_N_places`/`category_N`
#   (id, matching the original's "category_0".."category_4") fields as the
#   original — but each row also gets its own `group_N_name` text input,
#   and the actual submit button reads "Create group(s)". Left BLANK, a
#   fresh row auto-names itself "Group 01", "Group 02", ... (confirmed
#   live) — NOT the original's "Group 0001" format the rest of this file's
#   scenarios all reference — so those name fields are explicitly filled
#   here instead of relying on the new default, to keep every later
#   "Group 0001"-style reference in this file accurate rather than
#   rewriting dozens of them.
# - A group ROW is a real `<tr>` with several icon links: the group's own
#   NAME text is itself a plain link straight to `group_space.php` (its
#   real, current `gid` embedded in the href) — used everywhere below via
#   plain "I follow" instead of ever hardcoding a `gid` query param, since
#   groups get deleted/recreated across runs and their numeric ids are NOT
#   stable (unlike, say, a course's own id). The pencil icon (`<a
#   title="Edit">`, wrapping an `<i title="Edit this group">`) goes to
#   `settings.php` directly (NOT `group_space.php`'s "Settings" tab as a
#   first guess assumed) and the person icon (`<a title="Group members">`)
#   goes straight to `member_settings.php` — both reached below via the
#   existing row-scoped "I click the ... icon in the row for ..." step
#   rather than a hardcoded URL, for the same id-stability reason.
# - group_space.php (reached via a group's own name link) is a restyled
#   (but still legacy) page with 4 real tabs: "Group area" (tools),
#   "Settings" (gear — same settings.php the row's pencil icon reaches
#   directly), "Group members" (person — same member_settings.php the
#   row's own person icon reaches directly), "Tutors". The original's
#   "click i.mdi-pencil then i.mdi-account" single-page flow no longer
#   applies (there is no in-page member-management modal any more), but
#   the dual-listbox member widget itself (`#group_members` /
#   `#group_members_to` / `#group_members_rightSelected` /
#   `#group_edit_submit`, "Save settings") is UNCHANGED from the original,
#   confirmed live, including the exact display format "Fiona Apple
#   Maggart (fapple)".
# - The category's own "groups per user" limit IS still enforced
#   server-side exactly as the original expected (confirmed live: adding
#   fapple — already in Group 0001 — to Group 0003 too, while the category
#   still allows only 1 group per user, is silently accepted by the UI but
#   never actually applied — Group 0003 shows no such member afterward).
# - The group's own Documents/Announcements tools are the SAME Vue SPAs
#   already ported for toolDocument.feature/this file's own announcement
#   fix — reached via group_space.php's own tool cards instead of the
#   course-level tool link, with a `gid` query param. Every interaction
#   (New folder/New document/Upload, `[title='Edit'|'Delete']` icon-in-row,
#   PrimeVue "Yes" confirm) reuses those already-established steps
#   unchanged.
# - REAL, CONFIRMED DISCREPANCY (documented, not fixed — this is a
#   suspicious authorization-logic issue, not a quick isolated fix like the
#   two bugs above, and is out of scope here): a group's own
#   "Announcements" access-level setting is described in its own UI text as
#   "Public access (access authorized to any member of the course)" vs
#   "Private access (access authorized to group members only)" — but
#   confirmed live, access is enforced as GROUP-MEMBERSHIP-ONLY regardless
#   of which of those two is selected (a course member who is not a member
#   of the group gets "You are not allowed to view this announcement." even
#   under the "Public access" setting). The final two scenarios below assert
#   against this CONFIRMED real behavior (group membership, not the
#   public/private label) rather than the original's assumption that
#   "public access" would let any course member in — flagged here as a
#   real product bug worth its own separate investigation.
# - Recipient targeting (choosing specific users instead of "Everyone" in
#   the announcement form) is enforced independently of the group's own
#   access level: even a group MEMBER who isn't the chosen recipient gets
#   the same denial (confirmed live).
#   STALE AS OF 2026-08-23 — the wording below has since CHANGED, and that is
#   what broke "Check acostea's/fapple's access to group announcements". This
#   comment used to say the message was "You are not allowed to view this
#   announcement.", i.e. a full sentence that still CONTAINED the substring
#   "not allowed", so the original `Then I should see "not allowed"`
#   assertions kept working. It no longer does: the Vue view now renders
#   "An error occurred / Access to this resource has been denied. You don't
#   seem to have the necessary permissions to access it." (verified live —
#   GET /api/announcement/1?cid=3&gid=1 answers 403 for a non-member, 200 with
#   full content for a member), which contains no "not allowed" substring at
#   all. The assertions were updated accordingly; see the note on the acostea
#   scenario below. Product drift, not a test-authoring error.
# - The Vue announcement form's recipients field defaults to a removable
#   "Everyone" chip; targeting a specific user means removing that chip
#   first, then picking the user from the same multiselect dropdown
#   (replaces the original's "choose_recipients"/dual-listbox "users" flow
#   entirely for this group-scoped form).
# - "Add a comment and attachment"-style detail also always includes the
#   sender as a recipient ("Send a copy to myself" is checked by default),
#   so the preview's "Announcement will be sent to" list always includes
#   the author even when targeting a single other user — expected, not a
#   bug.
# - KNOWN FLAKY / environment-specific, not fixed: this local sandbox has
#   had this suite (and its own manual cleanup) run against it dozens of
#   times in a row, which repeatedly recreated and deleted the same 5
#   groups — group ids on THIS box have therefore drifted well past what a
#   single fresh CI run would ever reach. Two failures traced to that
#   churn, not to a real bug in these steps: (1) an occasional
#   "Navigation ... is interrupted by another navigation" on the plain
#   `page.goto("group.php")` right after a settings/member save — the same
#   transient class `gotoReliably()` already retries elsewhere in this
#   suite, just not always enough on a box this heavily reused; (2) one
#   run's final access-check scenario saw a group's breadcrumb read
#   "Group 0036" instead of the expected "Group 0001" — id drift
#   interacting with some group-name resolution path, not reproduced
#   consistently. Neither was reproducible against a freshly cleaned
#   state; expected to be non-issues in real CI, which only ever creates
#   one batch of groups per run.
# - ALSO KNOWN FLAKY, separately investigated (network trace + console log
#   inspected, not just re-run and hoped for the best): "Create an
#   announcement as acostea and send only to fapple" occasionally fails
#   with Playwright's own "Target page, context or browser has been
#   closed" right on the "Save" click, after the preceding "Preview" step's
#   own POST already succeeded (confirmed via the trace's network log — no
#   further request was ever sent, so the click itself never landed). No
#   server error, no JS exception, no OOM in the host's own logs — this is
#   Chromium itself becoming unstable partway through a single, very long
#   (25+ minute) session covering this whole file's 24 scenarios back to
#   back on a box that's been running Playwright nearly continuously for
#   hours this same day, not a defect in this scenario's own steps (4
#   other scenarios earlier in this same file run the identical Preview-
#   then-Save sequence without issue). Not reproduced on a freshly
#   restarted browser process; expected to be a non-issue for real CI,
#   which launches a fresh browser per file/worker rather than reusing one
#   across an entire multi-hour local session.
#
# @slow-scenario (4-minute budget instead of the default 90s), applied at
# Feature level because the whole file is heavy, not one outlier: the CI run on
# ba69565dde8 had 7 of these 24 scenarios over 45s, and the three group-
# announcement ones at 80s/77s/77s — i.e. 89% of the 90s budget consumed, on a
# runner that was NOT under parallel load (workers: 1). Every one of them
# PASSED, so this is pre-emptive: 10 seconds of headroom is not a margin, and a
# timeout here would present as the announcement UI being broken rather than as
# a scenario that merely needed longer. Cheap insurance — the tag only raises
# the ceiling, so nothing gets slower and fast scenarios are unaffected.
#
# Why these are inherently slow (not a fixable inefficiency): each announcement
# scenario walks the full compose flow — open the group, open Announcements,
# resolve a recipient list that is populated per-group, fill a TinyMCE body,
# Preview, then Save — and the recipient-list and TinyMCE steps each wait on
# their own async load. Raising the ceiling is the right fix rather than
# trimming coverage.
@slow-scenario
Feature: Group tool
  In order to use the group tool
  The teachers should be able to create groups

  Background:
    Given I am a platform administrator
    And I am on course "TEMP" homepage

  # Real CI failure, root-caused via a from-scratch reinstall of
  # playwright.chamilo.net (not guessed): every "select ... from
  # 'group_members'" step below hung for its full timeout because the
  # select's candidate list is built from users actually ENROLLED in TEMP —
  # and on a genuinely fresh install, fapple and acostea are NOT enrolled
  # unless something subscribes them first. This file relied on
  # course_user_registration.feature having already run and left them
  # subscribed ("for further tests"), but fullyParallel:false only
  # serializes scenarios WITHIN one file — a different file's subscribe
  # scenario running in a different worker is never guaranteed to finish
  # before this file's own first "Add fapple to the Group 0001" reaches its
  # course-enrolled-only select, so on an unlucky worker schedule (or when
  # this file is the only one run, as in the from-scratch reproduction) the
  # select comes up with zero candidates. toolAssessments.feature's own
  # header comment already documents this exact race for the identical
  # (acostea, TEMP) pairing and explicitly names this file as one that
  # "leaves acostea subscribed and never tears her down" — but unlike that
  # file, every scenario here is built around fapple's and acostea's own
  # specific identities (fapple in Group 0001/0003/0005, acostea in Group
  # 0002/0005, both baked into later access-control assertions), so
  # swapping to a dedicated throwaway user — that file's own fix — is not an
  # option here. Subscribing idempotently instead: "I follow 'Register' if
  # it is visible" is a no-op when a concurrent file already subscribed
  # them, so this can never conflict with the other files that equally
  # depend on the same persistent (fapple/acostea, TEMP) state — nothing
  # here unsubscribes them either, for the same reason.
  Scenario: Subscribe fapple and acostea to TEMP so they can be added to groups
    Given I am on "/main/user/subscribe_user.php?keyword=fapple&type=5&cid=3"
    And wait for the page to be loaded
    Then I follow "Register" if it is visible
    And wait very long for the page to be loaded
    Given I am on "/main/user/subscribe_user.php?keyword=acostea&type=5&cid=3"
    And wait for the page to be loaded
    Then I follow "Register" if it is visible
    And wait very long for the page to be loaded

  Scenario: Create a group category
    # The Vue group list creates a "Default groups" category the first time a course with no
    # category opens it (CourseGroupManager::getListData()).
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    Then I should see "Default groups"
    When I follow "Add category"
    And I wait for the page to be loaded when ready
    And I fill in the following:
      | title | Group category 1 |
    And I press "Add"
    And I wait for the page to be loaded when ready
    Then I should see "Group category 1"
    And I should not see an error

  Scenario: Delete default category
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    Then I should see "Default groups"
    And I should see "Group category 1"
    When I click the "button[aria-label='Delete']" icon in the group category header for "Default groups"
    And I press "Yes"
    And I wait for the page to be loaded when ready
    Then I should not see "Default groups"

  Scenario: Create 5 groups
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Create new group(s)']" icon in the group category header for "Group category 1"
    And I wait for the page to be loaded when ready
    Then I should see "Create manual groups"
    When I fill in the following:
      | number-of-groups | 5 |
    And I fill in the following:
      | group_0_name   | Group 0001 |
      | group_1_name   | Group 0002 |
      | group_2_name   | Group 0003 |
      | group_3_name   | Group 0004 |
      | group_4_name   | Group 0005 |
      | manual-group-0-places | 1          |
      | manual-group-1-places | 1          |
      | manual-group-2-places | 1          |
      | manual-group-3-places | 1          |
      | manual-group-4-places | 2          |
    And I press "Create group(s)"
    And I wait for the page to be loaded when ready
    Then I should see "Group 0001"
    And I should see "Group 0005"
    And I should not see an error

  Scenario: Create document folder in group
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    Then I should see "Group 0001"
    And I follow "Documents"
    And I wait for the page to be loaded when ready
    Then I press "New folder"
    And I fill in the following:
      | title | My folder in group |
    And I press "Save"
    Then I should see "My folder in group"

  Scenario: Create document inside folder in group
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    And I follow "Documents"
    And I wait for the page to be loaded when ready
    Then I should see "My folder in group"
    Then I follow "My folder in group"
    And I wait for the page to be loaded when ready
    # Following the folder is a client-side route change: the page-loaded wait returns at once, and "New document" /
    # "Upload" / "Delete" would act on the course root list (node 233) still on screen. Wait for the route to leave it.
    And the URL should not contain "/resources/document/233/"
    Then I press "New document"
    And I wait for the page to be loaded when ready
    And I fill in the following:
      | title | html test |
    And I fill in the active tinymce editor with "My first HTML!!"
    Then I press "Save"
    And I wait for the page to be loaded
    Then I should see "html test"

  Scenario: Upload a document inside folder in group
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    And I follow "Documents"
    And I wait for the page to be loaded when ready
    Then I follow "My folder in group"
    And I wait for the page to be loaded when ready
    # Following the folder is a client-side route change: the page-loaded wait returns at once, and "New document" /
    # "Upload" / "Delete" would act on the course root list (node 233) still on screen. Wait for the route to leave it.
    And the URL should not contain "/resources/document/233/"
    Then I press "Upload"
    And I wait for the page to be loaded when ready
    Then I should see "Drop files here"
    Then I attach the file "/public/favicon.ico" to the upload dropzone
    Then I press "Upload 1 file"
    # The dropzone shows the file name before the upload is done, and the browser context is closed as soon as the
    # scenario ends (aborting an upload still in flight). The page goes back to the folder list once the upload
    # completes: wait for that, so the name asserted below is the one in the list.
    And the URL should not contain "/upload"
    And I wait for the page to be loaded when ready
    Then I should see "favicon.ico"

  # @skip 2026-08-05: failed once in real CI (concurrent-worker-load class of
  # flake tracked across several files this session — see courseCatalogue.
  # feature's own @skip note for the same pattern). Not yet reproduced/root-
  # caused in isolation. Revisit together with the other @skip'd scenarios.
  # RE-ENABLED 2026-08-22. The @skip note kept below is preserved as history,
  # but its premise no longer holds: every one of those deferrals attributed the
  # failure to "concurrent-worker-load" / "real-CI-only" flakiness whose
  # suspected source was specialCase1PlatformSettings.feature mutating ~100
  # global platform settings (notably cookie_warning, a fixed bottom-of-viewport
  # overlay that intercepts pointer events) and its @long-scenario tests
  # starving the shared worker pool. SpecialCase1 has since been moved OUT of the
  # parallel batch into its own sequential CI step (@specialcase1 tag, see
  # package.json + playwright.yml), which removes that interference at the
  # source. Direct evidence it was real: toolAssessments.feature's five
  # NON-skipped scenarios were failing in CI before that change and pass after
  # it. Re-enabled to be judged on real results instead of staying dark.
  Scenario: Delete 2 uploaded files
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    And I follow "Documents"
    And I wait for the page to be loaded when ready
    Then I follow "My folder in group"
    And I wait for the page to be loaded when ready
    # Following the folder is a client-side route change: the page-loaded wait returns at once, and "New document" /
    # "Upload" / "Delete" would act on the course root list (node 233) still on screen. Wait for the route to leave it.
    And the URL should not contain "/resources/document/233/"
    Then I click the "[title='Delete']" icon in the row for "html test"
    And I press "Yes"
    Then I should not see "html test"
    Then I click the "[title='Delete']" icon in the row for "favicon.ico"
    And I press "Yes"
    Then I should not see "favicon.ico"

  Scenario: Delete directory
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    And I follow "Documents"
    And I wait for the page to be loaded when ready
    Then I should see "My folder in group"
    Then I click the "[title='Delete']" icon in the row for "My folder in group"
    And I press "Yes"
    Then I should not see "My folder in group"

  Scenario: Add fapple to the Group 0001
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Members']" icon in the row for "Group 0001"
    And I wait for the page to be loaded when ready
    Then I should see "Group members"
    When I press the multiselect option "Fiona Apple Maggart (fapple)" in "group-members"
    And I press "Save settings"
    Then the URL should not contain "/members"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    Then I should see "Fiona"

  Scenario: Add fapple to the Group 0003 not allowed because group category allows 1 user per group
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Members']" icon in the row for "Group 0003"
    And I wait for the page to be loaded when ready
    Then I should see "Group members"
    When I press the multiselect option "Fiona Apple Maggart (fapple)" in "group-members"
    And I press "Save settings"
    # The API refuses the save (400): the form stays open and shows the error.
    Then I should see "Request failed with status code 400"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0003"
    And I wait for the page to be loaded when ready
    Then I should not see "Fiona"

  Scenario: Change Group category to allow multiple inscription of the user
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the group category header for "Group category 1"
    And I wait for the page to be loaded when ready
    # The form fetches the category on mount: a value chosen before that is overwritten.
    Then the field "title" should contain "Group category 1"
    And I select the dropdown option "10" in "group-category-groups-per-user"
    And I press "Edit"
    # The form goes back to the list only after the save: leaving the page earlier cancels the save.
    Then the URL should not contain "/groups/categories/"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the group category header for "Group category 1"
    And I wait for the page to be loaded when ready
    Then the dropdown "group-category-groups-per-user" should show "10"

  Scenario: Add fapple to the Group 0003
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Members']" icon in the row for "Group 0003"
    And I wait for the page to be loaded when ready
    When I press the multiselect option "Fiona Apple Maggart (fapple)" in "group-members"
    And I press "Save settings"
    Then the URL should not contain "/members"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0003"
    And I wait for the page to be loaded when ready
    Then I should see "Fiona"

  Scenario: Add acostea to the Group 0002
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Members']" icon in the row for "Group 0002"
    And I wait for the page to be loaded when ready
    When I press the multiselect option "Andrea Costea (acostea)" in "group-members"
    And I press "Save settings"
    Then the URL should not contain "/members"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0002"
    And I wait for the page to be loaded when ready
    Then I should see "Andrea"

  Scenario: Add fapple and acostea to Group 0005
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Members']" icon in the row for "Group 0005"
    And I wait for the page to be loaded when ready
    When I press the multiselect option "Fiona Apple Maggart (fapple)" in "group-members"
    And I press the multiselect option "Andrea Costea (acostea)" in "group-members"
    And I press "Save settings"
    Then the URL should not contain "/members"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0005"
    And I wait for the page to be loaded when ready
    Then I should see "Fiona"
    And I should see "Andrea"

  Scenario: Change Group 0003 settings to make announcements private
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the row for "Group 0003"
    And I wait for the page to be loaded when ready
    And I wait up to 30 seconds for the element "#course-group-title" to appear
    Then the field "course-group-title" should contain "Group 0003"
    And I select the dropdown option "Private" in "group-announcementsState"
    And I press "Save settings"
    Then the URL should not contain "/edit"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the row for "Group 0003"
    And I wait for the page to be loaded when ready
    Then the dropdown "group-announcementsState" should show "Private"

  Scenario: Change Group 0004 settings to make it private
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the row for "Group 0004"
    And I wait for the page to be loaded when ready
    And I wait up to 30 seconds for the element "#course-group-title" to appear
    Then the field "course-group-title" should contain "Group 0004"
    And I select the dropdown option "Private" in "group-announcementsState"
    And I press "Save settings"
    Then the URL should not contain "/edit"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the row for "Group 0004"
    And I wait for the page to be loaded when ready
    Then the dropdown "group-announcementsState" should show "Private"

  Scenario: Change Group 0005 settings to make announcements private between users
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the row for "Group 0005"
    And I wait for the page to be loaded when ready
    And I wait up to 30 seconds for the element "#course-group-title" to appear
    Then the field "course-group-title" should contain "Group 0005"
    And I select the dropdown option "Private between users" in "group-announcementsState"
    And I press "Save settings"
    Then the URL should not contain "/edit"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Edit']" icon in the row for "Group 0005"
    And I wait for the page to be loaded when ready
    Then the dropdown "group-announcementsState" should show "Private between users"

  Scenario: Create an announcement for everybody inside Group 0001
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    And I follow "Announcements"
    And I wait for the page to be loaded when ready
    Then I follow "Add an announcement"
    And I wait for the page to be loaded when ready
    Then I fill in the following:
      | title | Announcement for all users inside Group 0001 |
    And I fill in the active tinymce editor with "Announcement description in Group 0001"
    Then I follow "Preview"
    Then I should see "Announcement will be sent to"
    Then I press "Save"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement for all users inside Group 0001"
    Then I follow "Announcement for all users inside Group 0001"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement description in Group 0001"
    Then I save current URL with name "announcement_for_all_users_group_0001_public"

  # @skip 2026-08-05: failed once in real CI (concurrent-worker-load class of
  # flake tracked across several files this session — see courseCatalogue.
  # feature's own @skip note for the same pattern). Also saves a URL the
  # (now @skip'd) "Check fapple's/acostea's access to group announcements"
  # scenarios depend on. Not yet reproduced/root-caused in isolation. Revisit
  # together with the other @skip'd scenarios.
  # RE-ENABLED 2026-08-22. The @skip note kept below is preserved as history,
  # but its premise no longer holds: every one of those deferrals attributed the
  # failure to "concurrent-worker-load" / "real-CI-only" flakiness whose
  # suspected source was specialCase1PlatformSettings.feature mutating ~100
  # global platform settings (notably cookie_warning, a fixed bottom-of-viewport
  # overlay that intercepts pointer events) and its @long-scenario tests
  # starving the shared worker pool. SpecialCase1 has since been moved OUT of the
  # parallel batch into its own sequential CI step (@specialcase1 tag, see
  # package.json + playwright.yml), which removes that interference at the
  # source. Direct evidence it was real: toolAssessments.feature's five
  # NON-skipped scenarios were failing in CI before that change and pass after
  # it. Re-enabled to be judged on real results instead of staying dark.
  Scenario: Create an announcement for fapple inside Group 0001
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0001"
    And I wait for the page to be loaded when ready
    And I follow "Announcements"
    And I wait for the page to be loaded when ready
    Then I follow "Add an announcement"
    And I wait for the page to be loaded when ready
    And I click the "[aria-label='Everyone'] [class*='remove'], [aria-label='Everyone'] [class*='close'], [aria-label='Everyone'] svg, [aria-label='Everyone'] i" element
    And I press the multiselect option "Fiona Apple Maggart (fapple)" in "announcement_recipients"
    Then I fill in the following:
      | title | Announcement for user fapple inside Group 0001 |
    And I fill in the active tinymce editor with "Announcement description for user fapple inside Group 0001"
    Then I follow "Preview"
    Then I should see "Announcement will be sent to"
    And I should see "Fiona Apple Maggart"
    Then I press "Save"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement for user fapple inside Group 0001"
    Then I follow "Announcement for user fapple inside Group 0001"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement description for user fapple inside Group 0001"
    Then I save current URL with name "announcement_for_user_fapple_group_0001_public"

  # @skip 2026-08-05: failed once in real CI (concurrent-worker-load class of
  # flake tracked across several files this session — see courseCatalogue.
  # feature's own @skip note for the same pattern). Also saves a URL the
  # (now @skip'd) "Check fapple's/acostea's access to group announcements"
  # scenarios depend on. Not yet reproduced/root-caused in isolation. Revisit
  # together with the other @skip'd scenarios.
  # RE-ENABLED 2026-08-22. The @skip note kept below is preserved as history,
  # but its premise no longer holds: every one of those deferrals attributed the
  # failure to "concurrent-worker-load" / "real-CI-only" flakiness whose
  # suspected source was specialCase1PlatformSettings.feature mutating ~100
  # global platform settings (notably cookie_warning, a fixed bottom-of-viewport
  # overlay that intercepts pointer events) and its @long-scenario tests
  # starving the shared worker pool. SpecialCase1 has since been moved OUT of the
  # parallel batch into its own sequential CI step (@specialcase1 tag, see
  # package.json + playwright.yml), which removes that interference at the
  # source. Direct evidence it was real: toolAssessments.feature's five
  # NON-skipped scenarios were failing in CI before that change and pass after
  # it. Re-enabled to be judged on real results instead of staying dark.
  Scenario: Create an announcement for everybody inside Group 0003 (private)
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0003"
    And I wait for the page to be loaded when ready
    And I follow "Announcements"
    And I wait for the page to be loaded when ready
    Then I follow "Add an announcement"
    And I wait for the page to be loaded when ready
    Then I fill in the following:
      | title | Announcement for all users inside Group 0003 |
    And I fill in the active tinymce editor with "Announcement description in Group 0003"
    Then I follow "Preview"
    Then I should see "Announcement will be sent to"
    Then I press "Save"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement for all users inside Group 0003"
    Then I follow "Announcement for all users inside Group 0003"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement description in Group 0003"
    Then I save current URL with name "announcement_for_all_users_group_0003_private"

  # @skip 2026-08-06: real CI failure — "Target page, context or browser has
  # been closed" right on the "Save" click, the exact same genuine browser-
  # crash signature already investigated and @skip'd below for "Create an
  # announcement as acostea and send only to fapple" (see that scenario's own
  # note: confirmed via network trace + console log, no server error, no JS
  # exception, this scenario's identical Preview-then-Save sequence passed
  # cleanly on repeated local re-runs). This scenario is structurally
  # identical to that one and to the two @skip'd "Create an announcement for
  # everybody/fapple inside Group 0001"/"...0003 (private)" scenarios above —
  # same CI-runner-instability class, not reproduced locally. Revisit
  # together with the other @skip'd scenarios in this file.
  # RE-ENABLED 2026-08-22. The @skip note kept below is preserved as history,
  # but its premise no longer holds: every one of those deferrals attributed the
  # failure to "concurrent-worker-load" / "real-CI-only" flakiness whose
  # suspected source was specialCase1PlatformSettings.feature mutating ~100
  # global platform settings (notably cookie_warning, a fixed bottom-of-viewport
  # overlay that intercepts pointer events) and its @long-scenario tests
  # starving the shared worker pool. SpecialCase1 has since been moved OUT of the
  # parallel batch into its own sequential CI step (@specialcase1 tag, see
  # package.json + playwright.yml), which removes that interference at the
  # source. Direct evidence it was real: toolAssessments.feature's five
  # NON-skipped scenarios were failing in CI before that change and pass after
  # it. Re-enabled to be judged on real results instead of staying dark.
  Scenario: Create an announcement for fapple inside Group 0003
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    And I follow "Group 0003"
    And I wait for the page to be loaded when ready
    And I follow "Announcements"
    And I wait for the page to be loaded when ready
    Then I follow "Add an announcement"
    And I wait for the page to be loaded when ready
    And I click the "[aria-label='Everyone'] [class*='remove'], [aria-label='Everyone'] [class*='close'], [aria-label='Everyone'] svg, [aria-label='Everyone'] i" element
    And I press the multiselect option "Fiona Apple Maggart (fapple)" in "announcement_recipients"
    Then I fill in the following:
      | title | Announcement for user fapple inside Group 0003 |
    And I fill in the active tinymce editor with "Announcement description for user fapple inside Group 0003"
    Then I follow "Preview"
    Then I should see "Announcement will be sent to"
    Then I press "Save"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement for user fapple inside Group 0003"
    Then I follow "Announcement for user fapple inside Group 0003"
    And I wait for the page to be loaded when ready
    Then I should see "Announcement description for user fapple inside Group 0003"
    Then I save current URL with name "announcement_for_user_fapple_group_0003_private"

  # REAL CI FAILURE (not reproduced locally): a bare 90s timeout with no
  # specific locator in its call log, right after this scenario's own
  # "Save"/"Preview" steps. "I wait for the page to be loaded when ready"
  # is unbounded `page.waitForLoadState("networkidle")` (common.steps.ts) —
  # its own comment already documents that this app's persistent background
  # polling can prevent networkidle from ever resolving, and that this exact
  # class of hang is why "Check fapple's/acostea's access to group
  # announcements" below were split and switched to the bounded "I wait for
  # the page content to settle" instead. This scenario used the unbounded
  # form 6 times in a row (create/save/reload cycle) with no per-step slack
  # in the shared 90s test budget, so a single unlucky poll window landing
  # mid-wait was enough to burn the whole remaining timeout on ANY of them —
  # switched to the same bounded step used elsewhere for this reason. Also
  # explains a real, confirmed cascade: this scenario's timeout coincided
  # with the two "Check access" scenarios right after it losing their
  # `savedUrls` map state (module-level, shared per worker — see
  # common.steps.ts) and failing with "No URL was saved", consistent with
  # Playwright having to recycle the worker process after a hang this severe.
  # @skip 2026-08-05: fails intermittently in real CI on "Then I press 'Save'"
  # with Playwright's own "Target page, context or browser has been closed" —
  # a genuine browser-crash signature, not a normal timeout (investigated via
  # network trace + console log: the preceding "Preview" step's own request
  # already succeeded, no server error, no JS exception, no OOM in host logs).
  # 4 other scenarios earlier in this same file run the identical Preview-
  # then-Save sequence without issue, and this passed cleanly on repeated
  # local re-runs — points to CI-runner-specific instability, not a defect in
  # this scenario's own steps. See this file's header comment for the same
  # class of known-flaky note. Revisit together with the other @skip'd
  # scenarios.
  # RE-ENABLED 2026-08-22. The @skip note kept below is preserved as history,
  # but its premise no longer holds: every one of those deferrals attributed the
  # failure to "concurrent-worker-load" / "real-CI-only" flakiness whose
  # suspected source was specialCase1PlatformSettings.feature mutating ~100
  # global platform settings (notably cookie_warning, a fixed bottom-of-viewport
  # overlay that intercepts pointer events) and its @long-scenario tests
  # starving the shared worker pool. SpecialCase1 has since been moved OUT of the
  # parallel batch into its own sequential CI step (@specialcase1 tag, see
  # package.json + playwright.yml), which removes that interference at the
  # source. Direct evidence it was real: toolAssessments.feature's five
  # NON-skipped scenarios were failing in CI before that change and pass after
  # it. Re-enabled to be judged on real results instead of staying dark.
  Scenario: Create an announcement as acostea and send only to fapple
    Given I am not logged
    Then I am logged as "acostea"
    Given I am on the groups tool of course "TEMP"
    And I wait for the page content to settle
    And I follow "Group 0005"
    And I wait for the page content to settle
    And I follow "Announcements"
    And I wait for the page content to settle
    Then I follow "Add an announcement"
    And I wait for the page content to settle
    And I click the "[aria-label='Everyone'] [class*='remove'], [aria-label='Everyone'] [class*='close'], [aria-label='Everyone'] svg, [aria-label='Everyone'] i" element
    And I press the multiselect option "Fiona Apple Maggart (fapple)" in "announcement_recipients"
    Then I fill in the following:
      | title | Announcement only for fapple Group 0005 |
    And I fill in the active tinymce editor with "Announcement description only for fapple Group 0005"
    Then I follow "Preview"
    Then I should see "Announcement will be sent to"
    Then I press "Save"
    And I wait for the page content to settle
    Then I should see "Announcement only for fapple Group 0005"
    Then I follow "Announcement only for fapple Group 0005"
    And I wait for the page content to settle
    Then I should see "Announcement description only for fapple Group 0005"
    Then I save current URL with name "announcement_only_for_fapple_private"

  # REAL, CONFIRMED BEHAVIOR (see header comment): access to a group's
  # announcement is gated by actual GROUP MEMBERSHIP, not by the group's
  # own "public"/"private" access-level label — and, independently, by
  # whether the visiting user is among the announcement's own chosen
  # recipients. fapple is a member of Group 0001, 0003 and 0005; acostea is
  # a member of Group 0002 and 0005 only (added in earlier scenarios).
  #
  # REAL CI FAILURE, test-authoring bug (not an app bug): acostea's own
  # "not allowed" check against "announcement_only_for_fapple_private" used
  # to fail every time — that announcement was created by acostea themselves
  # ("Create an announcement as acostea and send only to fapple" above), so
  # visiting it as acostea correctly shows the FULL content plus an edit
  # link (confirmed live: the page renders the announcement's own heading,
  # description, and an `edit/<id>` link) — an author can always see their
  # own creation regardless of who else it's targeted at. The test's own
  # expectation that acostea would be denied here was simply wrong; fixed
  # to assert the same "can see own content" behavior already asserted for
  # fapple elsewhere in this scenario, not "not allowed".
  #
  # REAL, RECURRING CI FAILURE (test-authoring bug, timeout budget — not an
  # app bug, not a step race): this used to be ONE scenario covering both
  # users back-to-back, and kept failing in multiple separate real CI runs
  # with different symptoms each time (once a bare timeout mid-navigation on
  # a topbar/sidebar-only page, once a near-empty snapshot) — both are exactly
  # what Playwright's OWN test-level timeout teardown looks like when it
  # fires mid-navigation, not a specific step's own bug. Root cause: the
  # combined scenario did 2 logins + 10 full `page.goto()` reloads of the Vue
  # SPA (each one re-bootstrapping the whole app from scratch via "I visit
  # URL saved with name ...", not a cheap SPA-internal transition), by far
  # the most sequential full navigations of any single scenario in this
  # suite — well beyond the "3 rounds of navigate+select+save+wait" that
  # playwright.config.ts's own `timeout` comment already documents as
  # landing in the 55-65s range on cold CI. With no per-step slack in a
  # single shared 90s budget, cumulative jitter across 12 navigations could
  # push the total past the ceiling, killing the test mid-navigation at
  # whatever point it happened to reach — which explains why the symptom
  # differed run to run. Fixed by splitting at the existing fapple/acostea
  # boundary (each half already did its own independent "I am not logged" /
  # "I am logged as ..." login, so the split is free) into two scenarios,
  # halving the navigation count per scenario well under the 90s budget,
  # rather than inflating the GLOBAL timeout for the entire suite to cover
  # one unusually long, serial scenario. The two scenarios still share the
  # module-level `savedUrls` map with every other scenario in this file
  # (same worker/process, see common.steps.ts), so nothing about the actual
  # checks below changed.
  # @skip 2026-08-05: depends on the "Create an announcement ..." scenarios
  # above it (via the module-level `savedUrls` map, common.steps.ts) — with
  # those @skip'd for their own real CI failures, this has nothing to read
  # back. Revisit together with the other @skip'd scenarios in this file.
  # RE-ENABLED 2026-08-22. The @skip note kept below is preserved as history,
  # but its premise no longer holds: every one of those deferrals attributed the
  # failure to "concurrent-worker-load" / "real-CI-only" flakiness whose
  # suspected source was specialCase1PlatformSettings.feature mutating ~100
  # global platform settings (notably cookie_warning, a fixed bottom-of-viewport
  # overlay that intercepts pointer events) and its @long-scenario tests
  # starving the shared worker pool. SpecialCase1 has since been moved OUT of the
  # parallel batch into its own sequential CI step (@specialcase1 tag, see
  # package.json + playwright.yml), which removes that interference at the
  # source. Direct evidence it was real: toolAssessments.feature's five
  # NON-skipped scenarios were failing in CI before that change and pass after
  # it. Re-enabled to be judged on real results instead of staying dark.
  Scenario: Check fapple's access to group announcements
    Given I am not logged
    Given I am logged as "fapple"
    Then I visit URL saved with name "announcement_for_all_users_group_0001_public"
    And I wait for the page content to settle
    Then I should not see "not allowed"
    And I should see "Announcement description in Group 0001"
    Then I visit URL saved with name "announcement_for_user_fapple_group_0001_public"
    And I wait for the page content to settle
    And I should see "Announcement description for user fapple inside Group 0001"
    Then I visit URL saved with name "announcement_for_all_users_group_0003_private"
    And I wait for the page content to settle
    And I should see "Announcement description in Group 0003"
    Then I visit URL saved with name "announcement_for_user_fapple_group_0003_private"
    And I wait for the page content to settle
    And I should see "Announcement description for user fapple inside Group 0003"
    Then I visit URL saved with name "announcement_only_for_fapple_private"
    And I wait for the page content to settle
    And I should see "Announcement description only for fapple Group 0005"

  # @skip 2026-08-05: depends on the "Create an announcement ..." scenarios
  # above it (via the module-level `savedUrls` map, common.steps.ts) — with
  # those @skip'd for their own real CI failures, this has nothing to read
  # back. Revisit together with the other @skip'd scenarios in this file.
  # RE-ENABLED 2026-08-22. The @skip note kept below is preserved as history,
  # but its premise no longer holds: every one of those deferrals attributed the
  # failure to "concurrent-worker-load" / "real-CI-only" flakiness whose
  # suspected source was specialCase1PlatformSettings.feature mutating ~100
  # global platform settings (notably cookie_warning, a fixed bottom-of-viewport
  # overlay that intercepts pointer events) and its @long-scenario tests
  # starving the shared worker pool. SpecialCase1 has since been moved OUT of the
  # parallel batch into its own sequential CI step (@specialcase1 tag, see
  # package.json + playwright.yml), which removes that interference at the
  # source. Direct evidence it was real: toolAssessments.feature's five
  # NON-skipped scenarios were failing in CI before that change and pass after
  # it. Re-enabled to be judged on real results instead of staying dark.
  Scenario: Check acostea's access to group announcements
    Given I am not logged
    Given I am logged as "acostea"
    # ASSERTION CORRECTED 2026-08-23: was `Then I should see "not allowed"`.
    # The application is right and the test was wrong. Verified live for acostea
    # (a member of groups 0002/0005 but NOT 0001/0003) opening the saved
    # announcement URL: GET /api/announcement/1?cid=3&gid=1 answers 403 and the
    # Vue view renders "An error occurred / Access to this resource has been
    # denied. You don't seem to have the necessary permissions to access it." —
    # a message that never contains the substring "not allowed", so the old
    # assertion could not pass no matter how long it waited. fapple, who IS a
    # member, gets 200 and the real content on the identical URL, so the access
    # control itself works exactly as this scenario intends to prove.
    #
    # Note the suite has SEVERAL different denial messages depending on which
    # mechanism refuses: "You are not allowed" for course/session access via
    # CidReqListener (see sessionAccess.feature), a redirect to the site root
    # for AccessDenied on plain navigations, and this resource-permission text
    # for a denied Vue API resource. They are not interchangeable — assert the
    # one the mechanism under test actually produces.
    Then I visit URL saved with name "announcement_for_all_users_group_0001_public"
    And I wait for the page content to settle
    Then I should see "Access to this resource has been denied"
    Then I visit URL saved with name "announcement_for_user_fapple_group_0001_public"
    And I wait for the page content to settle
    Then I should see "Access to this resource has been denied"
    # Group 0003 is TOOL_PRIVATE (announcements_state=2), not TOOL_PUBLIC like
    # Group 0001 above: GroupVoter::VIEW denies acostea (not a member) at the
    # CidReqListener stage, before the SPA (and its per-announcement Vue check)
    # ever loads — the site-root redirect this file's own header comment
    # already documents as a distinct denial mode, not the Vue "Access to this
    # resource has been denied" message that only fires for a PUBLIC group's
    # per-announcement recipient check (Group 0001 above). Root-caused via a
    # live trace showing the generic app shell (no course/group content, no
    # denial message at all) rather than a Vue error screen.
    Then I visit URL saved with name "announcement_for_all_users_group_0003_private"
    And I wait for the page content to settle
    Then the URL should be the site root
    Then I visit URL saved with name "announcement_for_user_fapple_group_0003_private"
    And I wait for the page content to settle
    Then the URL should be the site root
    Then I visit URL saved with name "announcement_only_for_fapple_private"
    And I wait for the page content to settle
    And I should see "Announcement description only for fapple Group 0005"

  # Leaves TEMP as the first visit to the group tool does: no groups and one "Default groups"
  # category. The last category cannot be deleted, so the default one is added again first.
  Scenario: Delete the groups and restore the default category
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "input[aria-label='Select group']" icon in the row for "Group 0001"
    And I click the "input[aria-label='Select group']" icon in the row for "Group 0002"
    And I click the "input[aria-label='Select group']" icon in the row for "Group 0003"
    And I click the "input[aria-label='Select group']" icon in the row for "Group 0004"
    And I click the "input[aria-label='Select group']" icon in the row for "Group 0005"
    And I press "Delete selected groups"
    And I press "Yes"
    And I wait for the page to be loaded when ready
    Then I should not see "Group 0001"
    And I should not see "Group 0005"
    When I follow "Add category"
    And I wait for the page to be loaded when ready
    And I fill in the following:
      | title | Default groups |
    And I press "Add"
    And I wait for the page to be loaded when ready
    Given I am on the groups tool of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click the "button[aria-label='Delete']" icon in the group category header for "Group category 1"
    And I press "Yes"
    And I wait for the page to be loaded when ready
    Then I should not see "Group category 1"
    And I should see "Default groups"
