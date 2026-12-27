Feature: Login user

  Scenario: Login as admin user successfully
    Given I am on "/login"
    And wait very long for the page to be loaded
    Then I should see "Sign in"
    When I fill in "admin" for "login"
    And I fill in "admin" for "password"
    And I press "Sign in"
    And wait for the page to be loaded when ready
    #Then I should see "MyCourses"
    Then I should not see an error

  Scenario: A refused login marks the username and the password until one of them changes
    Given I am on "/login"
    And wait very long for the page to be loaded
    When I fill in "no-such-user" for "login"
    And I fill in "not-the-password" for "password"
    And I press "Sign in"
    Then the field "login" should be marked as invalid
    And the field "password" should be marked as invalid
    When I fill in "another-password" for "password"
    Then the field "login" should not be marked as invalid
    And the field "password" should not be marked as invalid

#  Scenario: Login as admin
#    Given I am a platform administrator
#    And wait for the page to be loaded when ready
#    Then I should not see an error
