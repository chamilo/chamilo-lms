@administration @admin-session-add
Feature: Administrative session creation
  Scenario: Open the modern session creation form from the session list
    Given I am a platform administrator
    When I am on "/admin/session-list"
    Then I can open the session creation form without creating a session

  Scenario: A teacher cannot access the administrative session creation endpoint
    Given I am a teacher
    Then the administrative session creation endpoint denies access
