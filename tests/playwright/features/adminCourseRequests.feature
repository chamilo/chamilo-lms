@administration @admin-course-requests
Feature: Administrative course request navigation and permissions

  Scenario: Legacy bookmarks open the modern course request lists
    Given I am a platform administrator
    Then the administrative course request bookmarks use the Vue pages

  Scenario: Students cannot access the administrative course request API
    Given I am a student
    Then the administrative course request API denies access
