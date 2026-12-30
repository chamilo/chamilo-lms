# On /admin-dashboard/register/{courseId}, "Send course invitation" creates a new
# session with that course and that learner. Once the learner has such a session,
# sending again would create a duplicate session: the page offers "Resend invitation"
# instead, which restarts the existing session (open from now, for one week) and
# sends the invitation e-mail again.
#
# The date reset itself is pinned by
# tests/CoreBundle/Controller/Admin/SessionAdminResendInvitationTest.php; this
# feature covers what the administrator sees and does.
#
# Self-contained: creates its own course (RSNDINV) and learner (rsndinv), and
# deletes them, and the session the invitation created, at the end.
@administration
Feature: Resend a course invitation from the admin dashboard
  Session admins send the invitation again to a learner who already has the course

  Scenario: Create the course and the learner
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "Resend RSNDINV"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    Given I am on "/admin/user-add"
    And I wait very long for the page to be loaded
    And I fill in the following:
      | firstname | Rsndfirst           |
      | lastname  | Rsndlast            |
      | email     | rsndinv@example.com |
      | username  | rsndinv             |
    And I check the "No" radio button
    And I press "Add"
    And wait very long for the page to be loaded
    Then I should not see an error

  Scenario: The first invitation creates the session, the next one resends it
    Given I am a platform administrator
    And I am on "/admin-dashboard"
    And I wait up to 30 seconds for the element "#dashboard_search_title" to appear
    And I fill in "search_title" with "RSNDINV"
    And I wait up to 30 seconds for the element "text=Resend RSNDINV" to appear
    When I follow "Register student"
    And I wait up to 30 seconds for the element "input[name='lastname']" to appear
    And I fill in "lastname" with "Rsndlast"
    And I press "Search for student"
    # The results show the username, not the e-mail.
    And I wait up to 30 seconds for the element "td:has-text('rsndinv')" to appear
    # No session yet: only a new invitation is possible.
    Then I should see "Send course invitation"
    And I should not see "Resend invitation"
    When I press "Send course invitation"
    Then I should see "Course sent to rsndinv@example.com"
    # The learner now has a session with this course: sending again resends it.
    And I wait up to 30 seconds for the element "text=Resend invitation" to appear
    And I should not see "Send course invitation"
    When I press "Resend invitation"
    Then I should see "Invitation resent to rsndinv@example.com"
    And I should see "Resend invitation"

  Scenario: Delete the session, the course and the learner
    Given I am a platform administrator
    And I am on "/admin/session-list?list_type=all&keyword=RSNDINV"
    And I wait for the page to be loaded
    # The list loads its rows after the page: the step below gives up after 5 seconds.
    # The session is named "<last name> <first name> <course title>", without the
    # learner's code between parentheses.
    And I wait up to 30 seconds for the element "text=Rsndlast Rsndfirst Resend RSNDINV" to appear
    And I delete the session "Rsndlast Rsndfirst Resend RSNDINV" if present
    Given I am on "/admin/course-list?keyword=RSNDINV"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "Resend RSNDINV"
    And I press "Yes"
    And I wait for the page to be loaded
    Given I am on "/admin/user-list?keyword=rsndinv"
    And I wait for the page to be loaded
    And I click the "[title='Delete']" icon in the row for "rsndinv@example.com"
    And I press "Yes"
    And I wait for the page to be loaded
    # A plain delete only soft-deletes and keeps the username reserved: free it.
    When I am on "/admin/user-list?view=deleted&keyword=rsndinv"
    And I wait for the page to be loaded
    And I click the "[title='Delete permanently']" icon in the row for "rsndinv@example.com"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "rsndinv@example.com"
