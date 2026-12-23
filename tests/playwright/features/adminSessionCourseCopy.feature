@administration @admin-session-course-copy
Feature: Administrative session course copy
  Scenario: Open the modern copy form
    Given I am a platform administrator
    When I am on "/admin/session-course-copy"
    Then I can review the session course copy controls without copying resources
