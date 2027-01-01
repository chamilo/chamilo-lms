# Social groups: their creation, the invitations, the requests to join and the list of members.
Feature: Social Group
  In order to use the Social Network
  As an administrator
  I need to be able to create a social group, invite users and post a message

  Scenario: Create a social group
    Given I am a platform administrator
    When I create the open social group "Behat Test Group"
    Then I should see "Behat Test Group"
    And I should not see an error

  # @slow-scenario (4-minute budget, see the Before hook in common.steps.ts):
  # "I have a friend named ..." does 3 full logins and 2 logouts on its own
  # (admin -> fbaggins -> admin), plus find_users, send_invitation and the
  # add_friend fetch. That is the most session round-trips of any scenario in
  # the suite, and a trace of a timed-out run measured them at 6-12s each
  # (/login 11.7s, add_friend 9.1s, /logout 6.5s) — the default 90s is spent
  # before the logout-link assertion even starts, so the failure surfaces as
  # "login produced no session" rather than "this scenario is too long".
  @slow-scenario
  Scenario: Invite a friend to group
    Given I am a platform administrator
    And I have a friend named "fbaggins"
    When I invite the friend to the social group I just created
    Then I should see "Users already invited"
    And I should not see an error

  # The answers of a moderator are in socialGroupWaitingList.feature.
  @slow-scenario
  Scenario: Cancel a request to join a closed group
    Given I am a platform administrator
    When I create the closed social group "Closed group with a cancelled request"
    Then I should see "Closed group with a cancelled request"
    And I should not see an error
    Given I am a student
    When I open the social group I just created
    Then I should see "Closed group with a cancelled request"
    And I press "Join group"
    Then I should see "You already sent an invitation"
    And I should not see "Discussions"
    When I press "Cancel request"
    And I wait up to 30 seconds for the element "button:has-text('Join group')" to appear
    Then I should not see "You already sent an invitation"
    Given I am a platform administrator
    And I open the social group I just created
    Then I should see "Closed group with a cancelled request"
    And I delete the social group I just created

  Scenario: Browse the pages of the members of a group
    Given I am a platform administrator
    When I create the open social group "Group with many members"
    Then I should see "Group with many members"
    And I should not see an error
    And the social group I just created has 30 simulated members
    And I open the social group I just created
    And I click the "ul.tabs li:has-text('Members')" element
    Then I should see "member-24."
    And I should not see "member-25."
    When I click the ".group-members .p-paginator-next" element
    Then I should see "member-30."
    And I should not see "member-24."
    And I delete the social group I just created

  @slow-scenario
  Scenario: Join an open group from the list
    Given I am a platform administrator
    When I create the open social group "Open group to join from the list"
    Given I am a student
    And I am on "/resources/usergroups"
    When I click the ".group-item:has-text('Open group to join from the list') button" element
    Then I should see "User is subscribed to this group"
    And I should see "Discussions"
    Given I am a platform administrator
    And I open the social group I just created
    Then I should see "Open group to join from the list"
    And I delete the social group I just created
