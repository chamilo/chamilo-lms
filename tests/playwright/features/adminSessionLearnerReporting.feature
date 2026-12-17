@administration @admin-session-learner-reporting
Feature: Learner reporting from a session overview
  Scenario: Open the existing learner report and return to the same session
    Given I am a platform administrator
    When I am on "/admin/session-list"
    Then I can follow a session learner report and return to the session overview
