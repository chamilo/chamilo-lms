@administration @admin-course-enrollment
Feature: Administrative bulk course enrollment

  Scenario: Open the modern enrollment page from course administration
    Given I am a platform administrator
    When I am on "/admin/courses"
    Then I can open the modern course enrollment picker
    And invalid administrative enrollment selections are rejected

  Scenario: A teacher cannot access the administrative enrollment endpoints
    Given I am a teacher
    Then the administrative enrollment endpoints deny access
