# Ported from tests/behat/features/SpecialCase/newPlatform/SpecialCase2.feature
# (git show 98c77757ea6:...), its 6th and last scenario, "Teacher navigates
# sessions and course announcements" — see specialCase2Registration.feature
# and specialCase2TutorWorkflow.feature's own header comments for the rest of
# this same original scenario set and the 3-file split rationale agreed with
# the maintainer.
#
# Most of the original scenario's ground is ALREADY COVERED by existing,
# passing Playwright suites, confirmed by reading them rather than assuming:
# - Announcements (create, recipients, preview, send) — toolAnnouncement.feature.
# - Agenda events — toolAgenda.feature (which also documents, from a real
#   run, that the Vue general-agenda date pickers are read-only and can't be
#   set to an exact date at all — so the original's "4 events spanning
#   months" specifically can't be reproduced any more precisely than that
#   file already does).
# - Course creation — course.feature ("Create a course before testing").
# - Skill assignment + notification — specialCase2TutorWorkflow.feature's own
#   "assigns a skill and parkur01 is notified" scenario.
# Re-testing any of those here would just be duplicate coverage of the exact
# same UI, not a real gap — so this file only covers what's genuinely NEW:
# regular + "Doodle" (meeting-poll) surveys, with their email invitations,
# and posting to the social network wall. None of the three exists anywhere
# else in the suite (confirmed by grepping for their fields/labels first).
#
# Also NOT ported, same reasoning already used in specialCase2TutorWorkflow.feature:
# the open-question exercise take/correction portion (iframe-based exercise
# runtime, rewritten to Vue since — likely obsolete, and duplicate of
# coverage elsewhere) and anything keyed to specialCase1Sessions.feature's
# own self-cleaning course/session/learner (course id 15, sid=1, "Test
# Learner"/id 67) — that file tears its own fixtures down, so nothing here
# can depend on them still existing.
#
# Surveys: the legacy survey pages (create_new_survey.php, create_meeting.php,
# survey_invite.php, ...) were deleted; the two survey scenarios below drive the
# Vue Surveys tool instead (/resources/survey/<node>/...), which is the only
# survey UI. Confirmed live before writing:
# - The Surveys tool toolbar has icon-only links titled "Create survey" and
#   "Create meeting poll" (the Doodle-style survey); a row's "Publish" icon
#   opens the invitation form (recipients, mail subject/text, "Send mail").
# - The availability dates of both create forms are prefilled by the page
#   (today + some days; the meeting poll also proposes three date slots), so
#   no date has to be typed: the old hard-coded 2026-06 dates would now be in
#   the past anyway.
# - The survey code of a regular survey is a required plain field and must be
#   unique, hence the "unique value prefixed" step; the meeting poll derives
#   its code from the title, which therefore has to be unique too.
# - Publishing confirms with the platform's green toast, like the rest of the
#   Surveys tool (see toolSurveyNotifications.feature).
@common @long-scenario @specialcases @specialcase2
Feature: Special case 2 — teacher tools
  In order to validate the client's remaining SpecialCase2 workflow
  Teachers should be able to create surveys (regular and Doodle-style) and invite users to them,
  and any user should be able to post to the social network wall

  Scenario: Teacher creates a survey and sends an email invitation
    # TEMP (cid=3), which every other course.feature-adjacent file assumes,
    # doesn't exist on testparkur (confirmed live: a real "Course does not
    # exist" 404, not a stale-selector issue) — this platform was never
    # seeded via yarn test:playwright:seed-course. Each scenario in this file
    # creates its own throwaway course instead, matching the suite's
    # self-contained-file convention; teardown (deleting these courses) is
    # deferred to the same follow-up already planned for this file set's
    # other two files' own test accounts/data.
    Given I am a platform administrator
    When I am on "/admin/course-add"
    And I wait for the page to be loaded
    # A unique title, not a literal — re-running this exact scenario against
    # this shared, persistent dev box (this suite's own normal test-writing
    # iteration) leaves one same-titled leftover course per retry, and the
    # admin-course-list resolver below matches by title text: a literal would
    # silently resolve to an OLDER course from a past attempt instead of the
    # one this run just created (confirmed live — see the resolver step's own
    # comment in common.steps.ts).
    And I fill in "title" with a unique course title prefixed "SpecialCase2 Teacher Tools Survey "
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    And I submit the administrative course creation form
    And I wait very long for the page to be loaded
    # Not "Then I should see ..." here: course_add.php's own success redirect
    # lands on the UNFILTERED admin course list (confirmed live) — the same
    # pagination false-negative fixed in specialCase1Sessions.feature. The
    # resolver step below already navigates to the keyword-filtered list and
    # fails loudly if the row isn't found, so it doubles as this check.
    And I resolve the numeric id of the just-created course from the admin course list

    Given I am on the modern homepage of course "CURRENT"
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I click the "[title='Create survey']" element
    And I wait up to 60 seconds for the element "#survey_code" to appear
    And I fill in "survey_code" with a unique value prefixed "TESTSURVEY"
    And I fill in tinymce field "survey_title" with "Test survey"
    # The breadcrumb and the page heading also read "Create survey".
    And I click the "button:has-text('Create survey')" element
    Then I wait up to 60 seconds for the element "h2:has-text('Survey questions')" to appear

    When I am on the modern homepage of course "CURRENT"
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I click the "[title='Publish']" icon in the row for "Test survey"
    And I wait up to 60 seconds for the element "input[name='survey_mail_subject']" to appear
    And I fill in "survey_mail_subject" with "Test survey invitation"
    And I fill in "survey_mail_text" with "Please take the survey."
    And I press "Publish survey"
    Then I wait up to 60 seconds for the element ".p-toast-message-success" to appear

    # ---- TEARDOWN — self-contained: delete the throwaway course this
    # scenario created (the survey inside it goes with it). Still logged in
    # as admin from the top of this scenario.
    Then I delete the just-created course

  Scenario: Teacher creates a Doodle-style survey and invites parkur01
    Given I am a platform administrator
    When I am on "/admin/course-add"
    And I wait for the page to be loaded
    # See the previous scenario's own comment on why this is a unique title,
    # not a literal.
    And I fill in "title" with a unique course title prefixed "SpecialCase2 Teacher Tools Doodle "
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    And I submit the administrative course creation form
    And I wait very long for the page to be loaded
    And I resolve the numeric id of the just-created course from the admin course list

    # The survey invitation form only lists users actually SUBSCRIBED to the
    # current course, so the learner is subscribed first. course_user_
    # registration.feature's own subscribe_user.php?keyword=...&type=5 URL is
    # stale — confirmed live it now redirects to the modern Vue "Enroll users
    # to course" page, which ignores those query params entirely (empty
    # search box, empty results) — so this reuses the real, already-proven
    # Vue Subscribe-view flow from toolUsers.feature instead (including its
    # own documented settle/race fixes for that exact view).
    Given I am on the modern homepage of course "CURRENT"
    And I wait for the page to be loaded
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And I wait for the page content to settle
    And I wait for the element "[title='Register']" to appear
    And I fill in the following:
      | search | Learner |
    And I submit the field "search"
    And I wait for the page content to settle
    # First/Last name render as separate table cells (confirmed live — same
    # split-across-cells trap as toolUsers.feature's own "Mann", not "Aimee
    # Mann"), so this checks the Last name cell alone.
    Then I should see "Learner"
    # Not the plain "I click the ... element" step: a real run showed the
    # Subscribe view's own DataTable mask/re-render race (see common.steps.ts's
    # own comment on this new step) can hang the click for the ENTIRE
    # 15-minute scenario budget on this particular view.
    And I click the "[title='Register']" element despite an overlay
    And I wait for the page to be loaded
    Then I should see "subscribed to the course"

    # The Surveys tool's "Create meeting poll" form: a title and the dates,
    # which the page proposes itself (three slots), so only the title is typed.
    # It is unique because the survey code is derived from it.
    When I am on the modern homepage of course "CURRENT"
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I click the "[title='Create meeting poll']" element
    And I wait up to 60 seconds for the element "input[name='survey_title']" to appear
    And I fill in "survey_title" with a unique value prefixed "Test Doodle "
    And I click the "button:has-text('Create survey')" element
    Then I wait up to 60 seconds for the element ".p-toast-message-success" to appear

    When I am on the modern homepage of course "CURRENT"
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I click the "[title='Publish']" icon in the row for "Test Doodle"
    And I wait up to 60 seconds for the element "input[name='survey_mail_subject']" to appear
    And I select the survey recipient "Test Learner"
    And I check "send_mail"
    And I fill in "survey_mail_subject" with "Invitation Test Doodle"
    And I fill in "survey_mail_text" with "Vous etes invite a repondre a ce sondage."
    And I press "Publish survey"
    Then I wait up to 60 seconds for the element ".p-toast-message-success" to appear

    # The invitation mail reaches parkur01's inbox (the legacy invitation page recorded the
    # invitation but never delivered the mail, which this scenario used to flag).
    When I am logged as "parkur01" with password "Parkur01Test!"
    And I am on "/resources/messages"
    And I search the inbox for "Invitation Test Doodle"
    Then I wait up to 30 seconds for the element "tr:has-text('Invitation Test Doodle')" to appear

    # ---- TEARDOWN — self-contained: delete the throwaway course this
    # scenario created (parkur01's own subscription to it, and the meeting-
    # poll survey inside it, go with it). Back to admin, the invited learner was logged in.
    Given I am a platform administrator
    # Signing in as parkur01 with the terms on recorded her acceptance of the legal agreement. Put it back to
    # "not accepted", which is what specialCase2TutorWorkflow starts from when its tutor sends the agreement.
    And I resolve the user id for "parkur01"
    When I am on "/reporting/learners/USER_ID" with the resolved user id
    And I wait up to 30 seconds for the element "[data-testid='learner-legal-action']" to appear
    And I click the "[data-testid='learner-legal-action']" element
    And I click the ".p-confirmdialog-accept-button" element
    And I wait for the page to be loaded
    Then I should not see an error
    And I delete the just-created course

  Scenario: Admin posts a message to the social network wall
    # SocialWallPostForm.vue: "content-editor" (the Behat source's own
    # editor id, confirmed still accurate) is a BaseTinyEditor; the submit
    # control's accessible name is "Post" (a real label), not "send" — the
    # Behat source's own "span.mdi-send" was only ever the button's ICON,
    # confirmed live to no longer be how this button is reachable/labelled.
    Given I am a platform administrator
    When I am on "/social"
    And I wait for the page to be loaded
    And I fill in tinymce field "content-editor" with "voici mon poste"
    And I press "Post"
    And I wait for the page to be loaded
    Then I should see "voici mon poste"
    And I should not see an error
    # Not deleted: no delete control was found on the wall post itself
    # (SocialWall.vue) in the time budgeted for this — a minor, low-
    # consequence leftover compared to the accounts/courses.
    #
    # parkur01 itself is NOT deleted here, even though this file is the last
    # one to actually USE the account (its own two survey scenarios above,
    # after specialCase2TutorWorkflow.feature's own scenarios) — Playwright
    # runs this suite's spec files in plain alphabetical order, and
    # "specialCase2TeacherTools" sorts BEFORE "specialCase2TutorWorkflow"
    # ("Tea" < "Tut"), confirmed live: a real full-suite run with the
    # deletion placed here left TutorWorkflow's own scenarios running
    # AFTER this file with parkur01 already gone, failing everything that
    # depends on it. Logical last-consumer order and actual execution order
    # are NOT the same thing here — see specialCase2TutorWorkflow.feature's
    # own header comment, which owns this account's teardown instead.
