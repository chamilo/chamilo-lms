# Do not change shared portal settings in browser permission tests.
Feature: HR manager student linking access
  Scenario: A student cannot request HR manager links
    Given I am a student
    And I am on "/social/request-linking"
    And I wait very long for the page to be loaded
    Then I should not see "Request linking to student"

  Scenario: A teacher cannot request HR manager links
    Given I am a teacher
    And I am on "/social/request-linking"
    And I wait very long for the page to be loaded
    Then I should not see "Request linking to student"
