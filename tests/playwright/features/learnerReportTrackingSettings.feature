# Covers the three tracking settings of the learner report (/reporting/learners/:userId), ported from 1.11
# main/mySpace/myStudents.php:
# - display_session_subscription_column: every course of a session the user manages is listed, with a column and a
#   bulk action to subscribe the learner to a course or unsubscribe them from it;
# - improve_tracking_in_mystudent_php: the "Synthesis" block (progress per session, time spent last week with its
#   detail and export, time spent per week);
# - display_theoretical_time: the "Theoretical time" column (course extra field theoretical_time).
#
# Uses its own courses LDSET1 and LDSET2 and its own session, deleted at the end. mmosquera ("I am a teacher") is the
# general coach of the session: a coach sees the synthesis but does not manage the session, so they get no
# subscription column. The three settings are off by default and only change this report, so turning them on does
# not affect the files running in parallel.
@common
Feature: Learner report tracking settings
  In order to follow and manage a learner from their report
  As a platform administrator or a coach of the learner's session
  I need the synthesis, the theoretical time and the session subscription column of the learner report

  # Two legacy course forms in a row: more than the default 90 seconds on a loaded runner.
  @slow-scenario
  Scenario: Create the courses of the report
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "LDSET1"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "LDSET2"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    And I submit the administrative course creation form
    And wait very long for the page to be loaded
    And I am on "/admin/course-list?keyword=LDSET"
    And I wait for the page to be loaded
    Then I should see "LDSET1"
    And I should see "LDSET2"

  # Three legacy forms in a row (session, courses, users): more than the default 90 seconds on a loaded runner.
  @slow-scenario
  Scenario: Create the session with both courses, its coach and the learner
    Given I am a platform administrator
    And I am on "/admin/session-add"
    And I wait for the page to be loaded
    And I wait for the element "#title" to appear
    When I fill in the following:
      | title | Learner report settings test |
    And I replace the session tutors with "mmosquera"
    And I press "session_add_submit"
    And I wait for the page to be loaded
    Then I should see "Add courses to this session"
    And I choose "LDSET1" in the session enrollment list
    And I choose "LDSET2" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    Then I should see "Subscribe users to this session"
    And I choose "acostea" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    Then I should see "Learner report settings test"
    And I should see "acostea"

  # Three settings forms in a row: more than the default 90 seconds on a loaded runner.
  @slow-scenario
  Scenario: Admin turns the three settings on
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=display_session_subscription_column"
    And I wait for the page to be loaded
    And I select "Yes" from "form_display_session_subscription_column"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on "/admin/settings/search_settings?keyword=improve_tracking_in_mystudent_php"
    And I wait for the page to be loaded
    And I select "Yes" from "form_improve_tracking_in_mystudent_php"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on "/admin/settings/search_settings?keyword=display_theoretical_time"
    And I wait for the page to be loaded
    And I select "Yes" from "form_display_theoretical_time"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then I should not see an error

  Scenario: Admin sees the synthesis and the time spent last week
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    When I am on "/reporting/learners/USER_ID" with the resolved user id
    And I wait up to 30 seconds for the element "[data-testid='learner-synthesis']" to appear
    Then I should see "Synthesis"
    And I should see "Average progress in sessions"
    And I should see "Time spent in courses last week"
    And I should see the "[data-testid='learner-synthesis-sessions']:has-text('Learner report settings test')" element
    When I click the "[data-testid='learner-synthesis-weeks'] button.p-accordionheader" element
    Then I should see "Weekly time spent summary"
    When I click the "[data-testid='learner-synthesis-last-week'] button:has-text('Details')" element
    Then I wait up to 10 seconds for the element ".p-dialog:has-text('Time report')" to appear
    And I should not see an error

  Scenario: Admin exports the time spent last week
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    Then I trigger the download at "/api/global-reporting/export/learner-detail.csv?userId=USER_ID&timeReport=1" with the resolved user id

  Scenario: Admin sees the theoretical time and unsubscribes the learner from a course of the session
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    When I am on "/reporting/learners/USER_ID" with the resolved user id
    And I wait up to 30 seconds for the element "tr:has-text('LDSET2')" to appear
    Then I should see "Theoretical time"
    And I should see "Subscription"
    When I click the "tr:has-text('LDSET2') button[aria-label='Unsubscribe']" element
    And I press "Yes"
    # The course stays listed, now with the button to subscribe the learner again.
    Then I wait up to 30 seconds for the element "tr:has-text('LDSET2') button[aria-label='Subscribe']" to appear
    And I should see the "tr:has-text('LDSET1') button[aria-label='Unsubscribe']" element

  Scenario: Admin subscribes the learner again with the bulk action
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    When I am on "/reporting/learners/USER_ID" with the resolved user id
    And I wait up to 30 seconds for the element "tr:has-text('LDSET2') button[aria-label='Subscribe']" to appear
    And I click the "tr:has-text('LDSET2') .p-checkbox" element
    And I click the "[data-testid='learner-bulk-subscription'] button:has-text('Subscribe')" element
    Then I wait up to 30 seconds for the element "tr:has-text('LDSET2') button[aria-label='Unsubscribe']" to appear
    And I should not see an error

  Scenario: The coach of the session sees the synthesis but cannot manage the subscriptions
    Given I am not logged
    Given I am a teacher
    And I resolve the user id for "acostea"
    When I am on "/reporting/learners/USER_ID" with the resolved user id
    And I wait up to 30 seconds for the element "[data-testid='learner-synthesis']" to appear
    Then I should see the "[data-testid='learner-synthesis-sessions']:has-text('Learner report settings test')" element
    And I should see "Theoretical time"
    And I should see "LDSET1"
    And I should not see the "[data-testid='learner-bulk-subscription']" element
    And I should not see the "button[aria-label='Unsubscribe']" element
    And I should not see an error

  @slow-scenario
  Scenario: Admin turns the three settings off again
    Given I am not logged
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=display_session_subscription_column"
    And I wait for the page to be loaded
    And I select "No" from "form_display_session_subscription_column"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on "/admin/settings/search_settings?keyword=improve_tracking_in_mystudent_php"
    And I wait for the page to be loaded
    And I select "No" from "form_improve_tracking_in_mystudent_php"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on "/admin/settings/search_settings?keyword=display_theoretical_time"
    And I wait for the page to be loaded
    And I select "No" from "form_display_theoretical_time"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then I should not see an error

  Scenario: Without the settings the report shows none of the three features
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    When I am on "/reporting/learners/USER_ID" with the resolved user id
    And I wait up to 30 seconds for the element "tr:has-text('LDSET1')" to appear
    Then I should not see the "[data-testid='learner-synthesis']" element
    And I should not see "Theoretical time"
    And I should not see the "[data-testid='learner-bulk-subscription']" element

  Scenario: Delete the courses of the report
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-list?keyword=LDSET1"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "LDSET1"
    And I press "Yes"
    And I wait for the page to be loaded
    And I am on "/admin/course-list?keyword=LDSET2"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "LDSET2"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "LDSET2"

  Scenario: Delete the session of the report
    Given I am a platform administrator
    And I am on "/admin/session-list?keyword=Learner+report+settings+test"
    And wait for the page to be loaded
    And I click the ".mdi-delete" icon in the row for "Learner report settings test"
    And I press "Yes"
    And wait for the page to be loaded
    Then I should not see "Learner report settings test"
    And I should not see an error
