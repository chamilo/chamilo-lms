@administration @admin-user-import
Feature: Administrative user import

  Scenario: Import users from CSV through the old URL
    Given I am a platform administrator
    And I am on "/main/admin/user_import.php"
    Then the modern user import page is displayed
    When I select a unique user import fixture "csv"
    And I submit the user import fixture
    Then the user import has completed with 1 created account
    And the user import results are cleared when closed

  Scenario: Import users from XML
    Given I am a platform administrator
    And I am on "/admin/user-import"
    Then the modern user import page is displayed
    When I select a unique user import fixture "xml"
    And I submit the user import fixture
    Then the user import has completed with 1 created account

  Scenario: Reject duplicate user names within an upload
    Given I am a platform administrator
    And I am on "/admin/user-import"
    When I select a unique user import fixture "duplicate"
    And I submit the user import fixture
    Then the user import has completed with 1 created account
    And the user import shows a rejected record

  Scenario: Continue a paused import after reloading the page
    Given I am a platform administrator
    And I am on "/admin/user-import"
    When I select a unique user import fixture "resume"
    And I submit the user import fixture
    And I pause the user import after the first batch
    And I reload and continue the user import
    Then the user import has completed with 1 created account

  Scenario: Cancel a partially processed import
    Given I am a platform administrator
    And I am on "/admin/user-import"
    When I select a unique user import fixture "resume"
    And I submit the user import fixture
    And I pause the user import after the first batch
    And I cancel the pending user import
    Then no user import remains pending
    And the user import results are cleared when closed

  Scenario: A learner cannot access user import data
    Given I am a student
    Then the administrative user import API denies access
