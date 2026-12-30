@administration @admin-session-category
Feature: Administrative session categories
  Scenario: Create, edit and delete a disposable category and open its assignment page
    Given I am a platform administrator
    When I am on "/admin/session-categories"
    Then I can manage a disposable session category using the modern pages
