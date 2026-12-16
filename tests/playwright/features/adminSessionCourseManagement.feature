@administration @admin-session-course-management
Feature: Administrative session course management
  Scenario: Open and return from session course settings without changing data
    Given I am a platform administrator
    When I am on "/admin/session-list"
    Then I can navigate between the session overview, course list and course settings
