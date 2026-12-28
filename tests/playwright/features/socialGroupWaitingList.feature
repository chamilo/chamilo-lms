# Joining a closed social group takes the agreement of its moderators: a user asks, and a moderator
# answers from the group's waiting list. Each visit waits for the title: the join button shows before the
# group has loaded. group_add.php is still the legacy page that creates groups.
Feature: Social group waiting list
  In order to keep a closed group private
  As a group administrator
  I need to see who asks to join it, and to accept or deny them

  Scenario: Create a closed group
    Given I am a platform administrator
    And I am on "/main/social/group_add.php"
    And I wait for the page to be loaded
    When I fill in the following:
      | title | Closed group to be approved |
    And I fill in editor field "description" with "A closed group"
    And I select the value "2" from "visibility"
    And I press "submit"
    And wait very long for the page to be loaded
    Then I should not see an error
    And I remember the created group id

  Scenario: A student asks to join
    Given I am a student
    When I open the social group I just created
    Then I should see "Closed group to be approved"
    And I press "Join group"
    Then I should see "You already sent an invitation"
    And I should not see "Waiting list"

  Scenario: A teacher asks to join
    Given I am a teacher
    When I open the social group I just created
    Then I should see "Closed group to be approved"
    And I press "Join group"
    Then I should see "You already sent an invitation"

  Scenario: Someone who is not a moderator cannot read the waiting list
    Given I am a student
    When I open the waiting list of the social group I just created
    Then I should see "There are no users in the waiting list"
    And I should not see an icon with title "Add as simple user"

  Scenario: The group administrator accepts one request and denies the other
    Given I am a platform administrator
    When I open the social group I just created
    Then I should see "Closed group to be approved"
    And I follow "Waiting list"
    Then I should see "acostea"
    And I should see "mmosquera"
    When I click the "tr:has-text('acostea') button[title='Add as simple user']" element
    Then I should see "The user has been added"
    And I should not see "acostea"
    When I click the "tr:has-text('mmosquera') button[title='Deny access']" element
    And I press "Yes"
    Then I should see "The user has been deleted"
    And I should see "There are no users in the waiting list"

  Scenario: The accepted student is a member and the denied teacher may ask again
    Given I am a student
    When I open the social group I just created
    Then I should see "Closed group to be approved"
    Then I should see "Members"
    And I should not see "Join group"
    Given I am a teacher
    When I open the social group I just created
    Then I should see "Closed group to be approved"
    Then I should see "Join group"
    And I press "Join group"
    Then I should see "You already sent an invitation"

  Scenario: The group administrator adds a moderator
    Given I am a platform administrator
    When I open the waiting list of the social group I just created
    And I click the "tr:has-text('mmosquera') button[title='Add as moderator']" element
    Then I should see "User updated to moderator"
    Given I am a teacher
    When I open the social group I just created
    Then I should see "Closed group to be approved"
    Then I should see "Waiting list"

  Scenario: Delete the group
    Given I am a platform administrator
    And I open the social group I just created
    Then I should see "Closed group to be approved"
    And I delete the social group I just created
