@lot07b
Feature: User and course extra field administration
  Scenario Outline: Create, edit and delete a field through the administration interface
    Given I am a platform administrator
    When I manage a temporary "<handler>" extra field through Vue
    Then I should not see an error

    Examples:
      | handler |
      | user    |
      | course  |
