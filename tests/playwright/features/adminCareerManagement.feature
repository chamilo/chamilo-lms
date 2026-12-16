@administration @admin-career-management
Feature: Administrative careers and promotions
  Scenario: Create, edit, copy and delete disposable careers and promotions
    Given I am a platform administrator
    When I am on "/admin/careers"
    Then I can manage disposable careers and promotions without deleting sessions
