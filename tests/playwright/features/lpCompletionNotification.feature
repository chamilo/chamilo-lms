# UI contract coverage. The real progress, recipient selection and message persistence are
# covered by LearningPathCompletionNotificationTest; the notification endpoint is stubbed here
# so these scenarios do not change platform settings or deliver mail.
@common @tools
Feature: Learning path completion notification button
  Scenario: Create an isolated course for the notification button
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "LPCOMPNOTIFY"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    And I am on "/admin/course-list?keyword=LPCOMPNOTIFY"
    Then I should see "LPCOMPNOTIFY"

  Scenario: Enrol the learner and create a learning path
    Given I am a platform administrator
    And I am on course "LPCOMPNOTIFY" homepage
    And I wait for the page to be loaded
    And I press "Show all"
    And I wait for the page content to settle
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And I wait for the page to be loaded
    And I fill in "search" with "acostea"
    And I submit the field "search"
    And I wait for the page to be loaded
    And I click the "[title='Register']" element
    Then I should see "subscribed to the course"
    And I am on course "LPCOMPNOTIFY" homepage
    And I wait for the page to be loaded
    And I follow "Learning paths"
    And I wait for the page content to settle
    And I press "Create new learning path"
    And I wait for the page to be loaded
    And I fill in "lp-title" with "Notification lesson"
    And I press "Continue"
    And I wait for the page to be loaded
    And I am on course "LPCOMPNOTIFY" homepage
    And I wait for the page to be loaded
    And I follow "Learning paths"
    And I wait for the page content to settle
    When I press "Show"
    Then I should see an icon with title "Hide"

  Scenario: An incomplete learner cannot notify the teacher
    Given I am a student
    And the learning path completion notification state is "incomplete"
    And I am on course "LPCOMPNOTIFY" homepage
    And I follow "Learning paths"
    And I wait for the page content to settle
    Then the learning path completion notification button is "disabled"

  Scenario: A completed learner can notify the teacher
    Given I am a student
    And the learning path completion notification state is "complete"
    And I am on course "LPCOMPNOTIFY" homepage
    And I follow "Learning paths"
    And I wait for the page content to settle
    Then the learning path completion notification button is "enabled"
    When I press "I have finished the lessons, notify the teacher"
    Then I should see "Message Sent"
    And the learning path completion notification button is "disabled"

  Scenario: A rejected notification never reports success
    Given I am a student
    And the learning path completion notification state is "rejected"
    And I am on course "LPCOMPNOTIFY" homepage
    And I follow "Learning paths"
    And I wait for the page content to settle
    When I press "I have finished the lessons, notify the teacher"
    Then I should see "No teacher is available to receive the notification."
    And the learning path completion notification button is "enabled"

  Scenario: Tracking disabled hides the notification button
    Given I am a student
    And the learning path completion notification state is "hidden"
    And I am on course "LPCOMPNOTIFY" homepage
    And I follow "Learning paths"
    And I wait for the page content to settle
    Then I should see "Notification lesson"
    And the learning path completion notification button is "hidden"

  Scenario: Course management does not show the learner action
    Given I am a platform administrator
    And the learning path completion notification state is "complete"
    And I am on course "LPCOMPNOTIFY" homepage
    And I follow "Learning paths"
    And I wait for the page content to settle
    Then I should see "Notification lesson"
    And the learning path completion notification button is "hidden"

  Scenario: Delete the isolated course
    Given I am a platform administrator
    And I am on "/admin/course-list?keyword=LPCOMPNOTIFY"
    And I wait for the page to be loaded
    When I click the "[title='Delete']" icon in the row for "LPCOMPNOTIFY"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "LPCOMPNOTIFY"
