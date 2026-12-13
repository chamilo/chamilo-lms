@administration @admin-course-categories
Feature: Administrative course categories
  Scenario: Create, order, edit and delete a synthetic category tree
    Given I am a platform administrator
    When I manage a synthetic course category tree through the Vue administration

  Scenario: A student cannot manage course categories
    Given I am a student
    Then the administrative category data is denied to my account
