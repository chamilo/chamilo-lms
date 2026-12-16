@administration @admin-session-enrollment
Feature: Administrative session enrollment wizard
  Scenario: Open both modern enrollment steps without changing a session
    Given I am a platform administrator
    When I am on "/admin/session-list"
    Then I can open and use the session enrollment steps without saving

  Scenario: A teacher cannot access the administrative session enrollment endpoints
    Given I am a teacher
    Then the administrative session enrollment endpoints deny access
