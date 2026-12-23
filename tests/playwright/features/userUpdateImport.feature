@administration @admin-user-update-import
Feature: Administrative user update import

  Scenario: Update an existing user through the legacy URL using historical CSV
    Given I am a platform administrator
    And I create an isolated account for the user update import
    And I am on "/main/admin/user_update_import.php"
    Then the modern user update import page is displayed
    When I submit a user update import fixture "semicolon"
    Then the user update import finishes with 1 updated account and 0 errors
    And the isolated account has the updated phone number
    And the user update results are cleared when closed

  Scenario: Update using XML and reject unknown users
    Given I am a platform administrator
    And I create an isolated account for the user update import
    And I am on "/admin/user-update-import"
    When I submit a user update import fixture "xml"
    Then the user update import finishes with 1 updated account and 1 errors
    And the isolated account has the updated phone number
    And the user update results are cleared when closed

  Scenario: Pause and resume an update after the first batch
    Given I am a platform administrator
    And I create an isolated account for the user update import
    And I am on "/admin/user-update-import"
    When I submit a user update import fixture "resume"
    And I pause and reload the user update import
    Then the user update import finishes with 1 updated account and 50 errors
    And the isolated account has the updated phone number
    And the user update results are cleared when closed

  Scenario: Prevent learners from accessing the bulk update API
    Given I am a student
    Then the administrative user update import API denies access
