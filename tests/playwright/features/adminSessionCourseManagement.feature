@administration @admin-session-course-management
Feature: Administrative session course management
  Scenario: Open and return from session course settings without changing data
    Given I am a platform administrator
    And a disposable administrative session exists
    When I am on "/admin/session-list"
    Then I can navigate between the session overview, course list and course settings

  Scenario: Teardown — delete the disposable session
    Given I am a platform administrator
    And the disposable administrative session is removed
