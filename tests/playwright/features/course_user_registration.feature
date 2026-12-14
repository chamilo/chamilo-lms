Feature: Subscribe users to the course

  Background:
    Given I am a platform administrator

  Scenario: Subscribe "amann" as student to the course "TEMP"
    Given I make sure "amann" is subscribed to the course with id 3 with status 5

  Scenario: Unsubscribe user "amann" the course "TEMP"
    Given I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "[title='Search']" element
    And I fill in the following:
      | search | amann |
    And I press "Search"
    And I wait for the page to be loaded
    Then I should see "amann"
    And I click the "[title='Unsubscribe']" icon in the row for "amann"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "amann"

  Scenario: Subscribe "acostea" as student to the course "TEMP" (leave it subscribed for further tests)
    Given I make sure "acostea" is subscribed to the course with id 3 with status 5

  Scenario: Subscribe "fapple" as student to the course "TEMP" (leave it subscribed for further tests)
    Given I make sure "fapple" is subscribed to the course with id 3 with status 5

  Scenario: Subscribe "amann" again as student to the course "TEMP" (leave it subscribed for further tests)
    Given I subscribe "amann" to the course with id 3 with status 5
