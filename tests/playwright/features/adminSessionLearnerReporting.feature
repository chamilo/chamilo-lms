@administration @admin-session-learner-reporting
Feature: Learner reporting from a session overview
  Scenario: Open the existing learner report and return to the same session
    Given I am a platform administrator
    And a disposable administrative session exists
    When I am on "/admin/session-list"
    Then I can follow a session learner report and return to the session overview

  Scenario: Teardown — delete the disposable session
    Given I am a platform administrator
    And the disposable administrative session is removed
