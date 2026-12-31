# Covers forum.share_forums_in_sessions: inside a session, the threads of the base course forums and the posts made
# in them from the base course are shown too. A reply posted from a session stays in that session, and a base course
# thread can only be managed from the base course.
#
# Uses the shared TEMP course and its own session (learner acostea, coach jmontoya), forum category and forum, all
# deleted at the end. The setting itself is restored by the @settings-forumShareInSessions guard.
#
# The selectors and the "Loading" waits are the ones toolForum.feature confirmed against the Vue forum tool.
@settings-forumShareInSessions
Feature: Base course forums shared in sessions
  In order to let the learners of a session discuss the threads of the base course
  As a platform administrator
  I need to show the base course threads in sessions while keeping the session replies inside their session

  Scenario: Enable the sharing of the base course forums in sessions
    Given I am a platform administrator
    And I am on "/admin/settings/forum"
    And I wait for the page to be loaded
    When I select "Yes" from "form_share_forums_in_sessions"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then I should not see an error

  # Three legacy forms in a row (session, courses, users): more than the default 90 seconds on a loaded runner.
  @slow-scenario
  Scenario: Create the session with the TEMP course and a learner
    Given I am a platform administrator
    And I am on "/admin/session-add"
    And I wait for the page to be loaded
    And I wait for the element "#title" to appear
    When I fill in the following:
      | title | Forum sharing session test |
    And I replace the session tutors with "jmontoya"
    And I press "session_add_submit"
    And I wait for the page to be loaded
    Then I should see "Add courses to this session"
    And I choose "TEMP" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    Then I should see "Subscribe users to this session"
    And I choose "acostea" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    Then I should see "Forum sharing session test"
    And I should see "acostea"

  # Two dialogs in one scenario.
  @slow-scenario
  Scenario: Create a forum category and a forum in the base course
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Forum"
    And I wait until I no longer see "Loading"
    And I wait for the page content to settle
    When I click the "button[title='Add a category']" element
    And I wait for the element "#forum-category-title" to appear
    And I fill in "forum_category_title" with "Shared Forum Category"
    And I press "Create category"
    And I wait until I no longer see "Loading"
    And I click the "button[title='Add forum']" element
    And I wait for the element "#forum-title" to appear
    And I fill in "forum_title" with "Shared Forum"
    And I fill in tinymce field "forum-comment" with "Forum shared with the sessions"
    And I press "Create forum"
    And I wait until I no longer see "Loading"
    Then I should see "Shared Forum"
    And I should not see an error

  Scenario: Create a thread in the base course
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Forum"
    And I wait until I no longer see "Loading"
    And I follow "Shared Forum"
    And I wait until I no longer see "Loading"
    When I click the "a[href*='/new-thread']" element
    And I wait for the element "#forum-thread-title" to appear
    And I fill in "thread_title" with "Base Course Thread"
    And I fill in tinymce field "forum-thread-message" with "Message posted from the base course"
    And I press "Create thread"
    And I wait until I no longer see "Loading"
    Then I should see "Base Course Thread"
    And I should not see an error

  # Before the setting, this thread answered 404 inside a session ("Could not load the posts").
  @slow-scenario
  Scenario: The learner of the session reads the base course thread and replies to it
    Given I am not logged
    Given I am a student
    And I am on course "TEMP" homepage in session "Forum sharing session test"
    And I wait for the page to be loaded
    And I follow the course tool "Forum"
    And I wait until I no longer see "Loading"
    And I follow "Shared Forum"
    And I wait until I no longer see "Loading"
    And I follow "Base Course Thread"
    And I wait until I no longer see "Loading"
    Then I should see "Message posted from the base course"
    When I click the "a[title='Reply to this message']" element
    And I wait for the element "#forum-reply-title" to appear
    And I fill in "reply_title" with "Session Reply"
    And I fill in tinymce field "forum-reply-message" with "Reply posted from the session"
    And I press "Post reply"
    And I wait until I no longer see "Loading"
    Then I should see "Reply posted from the session"
    And I should see "Message posted from the base course"
    And I should not see an error

  # The reply posted from the session must not reach the base course.
  Scenario: The base course does not show the reply posted from the session
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Forum"
    And I wait until I no longer see "Loading"
    And I follow "Shared Forum"
    And I wait until I no longer see "Loading"
    And I follow "Base Course Thread"
    And I wait until I no longer see "Loading"
    Then I should see "Message posted from the base course"
    And I should not see "Reply posted from the session"
    And I should not see an error

  # Even a platform administrator cannot manage a base course thread from a session: the edit and delete actions of
  # the thread list are only offered in the base course, where the thread belongs.
  @slow-scenario
  Scenario: The base course thread cannot be managed from the session
    Given I am a platform administrator
    And I am on course "TEMP" homepage in session "Forum sharing session test"
    And I wait for the page to be loaded
    And I follow the course tool "Forum"
    And I wait until I no longer see "Loading"
    And I follow "Shared Forum"
    And I wait until I no longer see "Loading"
    Then I should see "Base Course Thread"
    And I should not see the "button[title='Edit thread']" element
    And I should not see the "button[title='Delete thread']" element
    When I follow "Base Course Thread"
    And I wait until I no longer see "Loading"
    Then I should see "Message posted from the base course"
    And I should see "Reply posted from the session"
    And I should not see an error

  Scenario: Disable the sharing of the base course forums in sessions
    Given I am a platform administrator
    And I am on "/admin/settings/forum"
    And I wait for the page to be loaded
    When I select "No" from "form_share_forums_in_sessions"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then I should not see an error

  # With the setting off, a session only shows its own threads again.
  Scenario: Without the setting the learner of the session no longer sees the base course thread
    Given I am not logged
    Given I am a student
    And I am on course "TEMP" homepage in session "Forum sharing session test"
    And I wait for the page to be loaded
    And I follow the course tool "Forum"
    And I wait until I no longer see "Loading"
    And I follow "Shared Forum"
    And I wait until I no longer see "Loading"
    Then I should not see "Base Course Thread"
    And I should not see an error

  # Deleting the forum also deletes its thread and every post of it, the session reply included.
  Scenario: Delete the forum and the forum category
    Given I am not logged
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Forum"
    And I wait until I no longer see "Loading"
    When I click the "button[title='Delete']" icon for the forum "Shared Forum"
    And I wait for the element ".p-confirmdialog" to appear
    And I press "Yes"
    And I wait until I no longer see "Forum shared with the sessions"
    And I click the "button[title='Delete']" icon for the forum category "Shared Forum Category"
    And I wait for the element ".p-confirmdialog" to appear
    And I press "Yes"
    And I wait until I no longer see "Shared Forum Category"
    Then I should not see an error

  Scenario: Delete the session
    Given I am a platform administrator
    And I am on "/admin/session-list?keyword=Forum+sharing+session+test"
    And I wait for the page to be loaded
    And I click the ".mdi-delete" icon in the row for "Forum sharing session test"
    And I press "Yes"
    And wait for the page to be loaded
    Then I should not see "Forum sharing session test"
    And I should not see an error
