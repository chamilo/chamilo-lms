@administration @admin-session-edit
Feature: Administrative session edition
  Scenario: Open the modern general and catalogue tabs without modifying a session
    Given I am a platform administrator
    And a disposable administrative session exists
    When I am on "/admin/session-list"
    Then I can open both session edit tabs and return to the overview

  Scenario: Teardown — delete the disposable session
    Given I am a platform administrator
    And the disposable administrative session is removed
