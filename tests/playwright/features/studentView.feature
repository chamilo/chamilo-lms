# The student view used to be driven by an isStudentView URL parameter that every tool
# forwarded to its own API calls. It is now a single session state, toggled only by the
# button in the course tool header (StudentViewButton.vue, mounted by SectionHeader).
#
# What these scenarios pin is precisely what used to be broken: the toggle changing what
# the user sees WITHOUT a navigation. The views watched route.query.isStudentView, which
# never changes when the button is pressed, so the server-computed canManage stayed frozen
# from the initial load and the button did nothing. Hence there is deliberately no
# "I am on ..." step between pressing the button and asserting.
#
# Selector note, confirmed live: the button is a BaseToggleButton, and BaseButton renders
# the MDI icon as a ligature glyph INSIDE the <button>, so its accessible name is
# "󰈉 Switch to student view" — the glyph, then the label. The shared "I press" step tries
# getByRole("button", { name, exact: true }) before falling back to a substring match, and
# the exact tier therefore misses. These scenarios click ".studentview-button" instead,
# which is the class the component sets on itself, and assert the label separately with
# "I should see". Do not "simplify" them back to `I press "Switch to student view"`.
#
# Roles: the platform administrator reaches the button through ROLE_ADMIN and the teacher
# through ROLE_CURRENT_COURSE_TEACHER. Both are worth running, because only the teacher
# exercises the alignment between the button's own visibility rule
# (securityStore.isCourseAdmin) and the backend gate on /toggle_student_view. A session
# coach is the third role with access, but no session-coach fixture user exists in the
# shared seeds, so that path is not covered here.
@common @tools
Feature: Student view
  In order to confirm what a learner will see
  As a teacher
  I want one button that switches my own permissions without leaving the page

  # TEMP is a shared fixture, but the seed only subscribes the administrator, so the
  # teacher and student scenarios below subscribe their own users first — the same
  # subscribe-before-using-the-tool convention toolExerciseTeacher.feature and
  # toolReporting.feature follow. The teacher's subscription is idempotent (see its scenario); the student's is only
  # asserted, because she is already subscribed by the time this file runs.
  # Idempotent: other features (the Hot Potatoes ones, which sort before this file) subscribe the same teacher to TEMP
  # first, and the Users tool's own Add flow finds nobody to register once she is subscribed. So subscribe her through
  # the direct page ("Register" is not shown when she already is), then check her ROLE in the Users tool.
  Scenario: Subscribe the teacher to the course
    Given I am a platform administrator
    And I make sure "mmosquera" is subscribed to the course with id 3 with status 1
    # Verify the ROLE, not merely that a subscription happened. A learner subscription would satisfy a bare
    # "subscribed" check just as well, which is how this fixture once spent a whole CI run doing the wrong thing while
    # reporting success (2026-08-26): all 22 teacher scenarios below then failed on a missing "Switch to student view".
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "[role='tab']:has-text('Teachers')" element
    # Gate on the tab having ACTUALLY switched before reading the list: networkidle resolves on a lull, not on the
    # re-render, and the role a subscription gets is decided by the active tab.
    Then the URL should contain "type=1"
    And I should see "Mosquera"

  # Asserts acostea's subscription rather than creating it, because by the time
  # this file runs she is ALREADY subscribed and re-subscribing is impossible.
  #
  # Under `workers: 1` Playwright runs files in sorted order, which is fixed:
  # course_user_registration.feature is file #24 and this one is #39. That file's
  # own scenario is literally named 'Subscribe "acostea" as student to the course
  # "TEMP" (leave it subscribed for further tests)'. The subscribe view excludes
  # users who are already subscribed, so the version of this scenario that
  # searched for her and clicked Register found no "Costea" row at all — which is
  # precisely the non-idempotency the header comment above warns about, and how
  # it failed in CI on 2026-08-26.
  #
  # Asserting is the right shape here: acostea being a course learner is a
  # PRECONDITION of the scenarios below, not something this file owns. If the
  # provider file ever stops leaving her subscribed, this fails immediately and
  # says so, instead of the student scenario failing later for a reason that
  # looks unrelated.
  Scenario: The student is subscribed to the course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    # No URL assertion here, deliberately. A first version of this checked for
    # "type=5" and failed: the default Learners view carries NO type parameter at
    # all (measured — the URL is /resources/course-users/231/?cid=3&gid=0), because
    # CourseUserListView.vue only puts one in the URL when changeType() runs from
    # an explicit tab press. userType then defaults to STUDENT, so arriving fresh
    # from the tool card already IS the Learners list, and there is nothing to
    # assert. Note the "type=1" check in the teacher scenario above is valid for
    # the opposite reason: that one follows a real tab press.
    And I should see "Costea"

  Scenario: The administrator loses the course description actions in the student view
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow "Course description"
    And I wait for the page to be loaded
    Then I should see the "span.mdi-image-text" element
    When I click the ".studentview-button" element
    And I wait for the page content to settle
    Then I should not see the "span.mdi-image-text" element
    And I should see "Switch to teacher view"
    When I click the ".studentview-button" element
    And I wait for the page content to settle
    Then I should see the "span.mdi-image-text" element
    And I should see "Switch to student view"

  Scenario: The teacher loses the course description actions in the student view
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow "Course description"
    And I wait for the page to be loaded
    And I wait up to 60 seconds for the element "span.mdi-image-text" to appear
    When I click the ".studentview-button" element
    And I wait for the page content to settle
    Then I should not see the "span.mdi-image-text" element
    When I click the ".studentview-button" element
    And I wait up to 60 seconds for the element "span.mdi-image-text" to appear

  # Forum is the regression guard for the phase that deleted forumService's blanket
  # injection of the parameter: its views had no watcher at all, and what the student view
  # changes there is server-side (the collection providers filter hidden categories,
  # forums, threads and posts), so the list itself has to be refetched.
  Scenario: The teacher loses the forum management actions in the student view
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    # "Forum", singular: AbstractTool::getTitleToShow() has no plural case for it, so the
    # tile label is ucfirst('forum').
    And I follow the course tool "Forum"
    And I wait for the page content to settle
    Then I should see the "button[aria-label='Add a category']" element
    When I click the ".studentview-button" element
    And I wait for the page content to settle
    Then I should not see the "button[aria-label='Add a category']" element
    When I click the ".studentview-button" element
    And I wait for the page content to settle
    Then I should see the "button[aria-label='Add a category']" element

  # The switch only exists where a SectionHeader is mounted, so a tool whose landing view
  # has no header silently has no switch at all — which is exactly how most course tools
  # ended up without it. Presence per tool is therefore its own regression guard, separate
  # from the toggle behaviour pinned above; it is asserted for every course tool the teacher
  # can reach except Reporting, which is deliberately left out (entering the student view
  # revokes the very permission that grants access to it).
  #
  # The URL step comes first on purpose: the tool card the scenario just clicked is a
  # client-side route change, and the course homepage it leaves ALSO has the switch (mounted
  # by CourseHome's own SectionHeader), so asserting the label straight away would pass
  # against the old page. Waiting for the destination URL — auto-retrying — is what makes
  # the following assertion belong to the tool page.
  Scenario Outline: The teacher sees the student view switch in the <tool> tool
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "<tool>"
    Then the URL should contain "<path>"
    And I should see "Switch to student view"

    Examples:
      | tool               | path                           |
      | Agenda             | /resources/ccalendarevent      |
      | Announcements      | /resources/announcement/       |
      | Assignments        | /resources/assignment/         |
      | Attendances        | /resources/attendance/         |
      | Course description | /resources/course-description/ |
      | Course progress    | /resources/course-progress/    |
      | Documents          | /resources/document/           |
      | Dropbox            | /resources/dropbox/            |
      | Tests              | /resources/exercise/           |
      | Forum              | /resources/forum/              |
      | Glossary           | /resources/glossary/           |
      | Assessments        | /resources/gradebook/          |
      | Groups             | /resources/course-users/       |
      | Learning paths     | /resources/lp/                 |
      | Links              | /resources/links/              |
      | Users              | /resources/course-users/       |
      | Notebook           | /resources/notebook/           |
      | Portfolio          | /resources/portfolio/          |
      | Surveys            | /resources/survey/             |
      | Wiki               | /resources/wiki/               |

  # Pins the button's own visibility rule: it is gated on securityStore.isCourseAdmin,
  # which is exactly the backend gate of /toggle_student_view, so a learner never sees it.
  # The "Course description" assertion is what stops this passing vacuously: without it, a
  # student who could not reach the course at all would also "not see" the button.
  Scenario: The student never sees the switch
    Given I am a student
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    Then I should see "Course description"
    And I should not see "Switch to student view"
    And I should not see "Switch to teacher view"
