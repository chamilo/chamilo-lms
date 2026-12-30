@administration @admin-session-user-courses
Feature: Administrative session learner course access
  Scenario: Inspect course access and return to the same session without modifying subscriptions
    Given I am a platform administrator
    And a disposable administrative session exists
    When I am on "/admin/session-list"
    Then I can open a session learner's course access form and return to the session overview

  Scenario: Teardown — delete the disposable session
    Given I am a platform administrator
    And the disposable administrative session is removed
