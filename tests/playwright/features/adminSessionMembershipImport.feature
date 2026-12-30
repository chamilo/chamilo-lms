@administration @admin-session-membership-import
Feature: Administrative session membership import
  Scenario: Inspect the session import form and return without modifying enrollments
    Given I am a platform administrator
    And a disposable administrative session exists
    When I am on "/admin/session-list"
    Then I can open a session membership import form and return to the session overview

  Scenario: Inspect the HRM CSV import form without modifying assignments
    Given I am a platform administrator
    When I am on "/admin/session-hrm-import"
    Then I can inspect the HRM CSV import form

  Scenario: Teardown — delete the disposable session
    Given I am a platform administrator
    And the disposable administrative session is removed
