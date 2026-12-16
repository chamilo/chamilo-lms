@administration @admin-course-add
Feature: Independent administrative course creation

  Scenario: Display the administrative creation form and its configured options
    Given I am a platform administrator
    And I am on "/admin/course-add"
    Then the independent administrative course creation form is displayed
    And the administrative course creation API rejects an invalid selection

  Scenario: Prevent learners from accessing administrative course creation
    Given I am a student
    Then the administrative course creation API denies access

  Scenario: Create a synthetic course through the legacy bookmark
    Given I am a platform administrator
    And I am on "/main/admin/course_add.php"
    Then the independent administrative course creation form is displayed
    When I create a unique synthetic administrative course
    Then the new synthetic administrative course is visible in the course list

  Scenario: The course management links open the new form
    Given I am a platform administrator
    And I am on "/admin/courses"
    Then the administrative course creation link points to Vue
    Given I am on "/admin/course-list"
    Then the administrative course creation link points to Vue
