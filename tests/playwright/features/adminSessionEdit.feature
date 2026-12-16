@administration @admin-session-edit
Feature: Administrative session edition
  Scenario: Open the modern general and catalogue tabs without modifying a session
    Given I am a platform administrator
    When I am on "/admin/session-list"
    Then I can open both session edit tabs and return to the overview
