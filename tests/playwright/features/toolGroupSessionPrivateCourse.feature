# A learner subscribed to a private course only through a session has no
# course_rel_user row of the base course. GroupVoter used to require one for
# every private (Course::REGISTERED) course, so such a learner saw the group
# list but was sent back to the homepage with "You're not allowed in this
# group" when opening their own group (refs BT#23913).
#
# TEMPPRIVATE is the shared private course of course.feature ("Create a
# private course before testing"); acostea is not subscribed to it outside
# the session created here.
#
# The group list only renders a group's name as a link when the user may
# open that group (CourseGroupListView.vue), so the link itself is what the
# learner scenarios check, before following it into the group area.
@common @tools
Feature: Groups of a private course used in a session
  In order to work with my group inside a session
  As a learner subscribed to a private course only through that session
  I need to enter the groups I am a member of, from inside the session, and only those

  Scenario: Create a session with the private course and a learner
    Given I am a platform administrator
    And I am on "/admin/session-list?keyword=Private+course+groups+session"
    And I wait for the page to be loaded
    And I delete the session "Private course groups session" if present
    And I am on "/admin/session-add"
    And I wait for the page to be loaded
    And I wait for the element "#title" to appear
    When I fill in the following:
      | title | Private course groups session |
    And I press "session_add_submit"
    And wait very long for the page to be loaded
    Then I should see "Add courses to this session"
    When I choose "TEMPPRIVATE" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    Then I should see "Subscribe users to this session"
    When I choose "acostea" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    Then I should see "Private course groups session"
    And I should see "acostea"

  Scenario: Create two groups in the session, with acostea in the first one only
    Given I am a platform administrator
    And I am on course "TEMPPRIVATE" homepage in session "Private course groups session"
    And I wait for the page to be loaded
    And I follow the course tool "Groups"
    And I wait for the page to be loaded when ready
    When I follow "Create new group(s)"
    And I wait for the page to be loaded when ready
    Then I should see "Create manual groups"
    When I fill in the following:
      | number-of-groups | 2 |
    And I fill in the following:
      | group_0_name          | Session group A |
      | group_1_name          | Session group B |
      | manual-group-0-places | 5               |
      | manual-group-1-places | 5               |
    And I press "Create group(s)"
    And I wait for the page to be loaded when ready
    Then I should see "Session group A"
    And I should see "Session group B"
    When I click the "[aria-label='Members']" icon in the row for "Session group A"
    And I wait for the page to be loaded when ready
    Then I should see "Group members"
    When I press the multiselect option "Andrea Costea (acostea)" in "group-members"
    And I press "Save settings"
    Then the URL should not contain "/members"
    # Saving the members opens the area of the group, not the group list.
    # Session group B keeps no member: acostea is not one of them.
    When I am on course "TEMPPRIVATE" homepage in session "Private course groups session"
    And I wait for the page to be loaded
    And I follow the course tool "Groups"
    And I wait for the page to be loaded when ready
    Then I should see "Session group B"
    # A new group takes the settings of "Default groups", where every tool is off: nobody could enter it.
    When I click the "[aria-label='Edit']" icon in the row for "Session group A"
    And I wait up to 30 seconds for the element "#course-group-title" to appear
    And I select the dropdown option "Private" in "group-docState"
    And I press "Save settings"
    Then the URL should not contain "/edit"

  Scenario: The learner enters their group from inside the session
    Given I am not logged
    And I am logged as "acostea"
    And I am on course "TEMPPRIVATE" homepage in session "Private course groups session"
    And I wait for the page to be loaded
    And I follow the course tool "Groups"
    And I wait for the page to be loaded when ready
    Then I should see the "tr:has-text('Session group A') a:has-text('Session group A')" element
    When I follow "Session group A"
    And I wait for the page to be loaded when ready
    Then I should not see "You're not allowed in this group"
    And I should see "Session group A"
    And I should not see an error

  Scenario: The learner does not enter a group they are not a member of
    Given I am not logged
    And I am logged as "acostea"
    And I am on course "TEMPPRIVATE" homepage in session "Private course groups session"
    And I wait for the page to be loaded
    And I follow the course tool "Groups"
    And I wait for the page to be loaded when ready
    Then I should see "Session group B"
    And I should not see the "tr:has-text('Session group B') a:has-text('Session group B')" element

  Scenario: Delete the groups and the session
    Given I am a platform administrator
    And I am on course "TEMPPRIVATE" homepage in session "Private course groups session"
    And I wait for the page to be loaded
    And I follow the course tool "Groups"
    And I wait for the page to be loaded when ready
    When I click the "[aria-label='Delete']" icon in the row for "Session group A"
    And I press "Yes"
    And I wait for the page to be loaded when ready
    Then I should not see "Session group A"
    When I click the "[aria-label='Delete']" icon in the row for "Session group B"
    And I press "Yes"
    And I wait for the page to be loaded when ready
    Then I should not see "Session group B"
    When I am on "/admin/session-list?keyword=Private+course+groups+session"
    And I wait for the page to be loaded
    And I delete the session "Private course groups session" if present
    And I am on "/admin/session-list?keyword=Private+course+groups+session"
    And I wait for the page to be loaded
    Then I should not see "Private course groups session"
