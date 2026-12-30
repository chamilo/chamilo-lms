@administration @admin-session-course-copy
Feature: Administrative session course copy
  Scenario: Open the modern copy form from the old URL
    Given I am a platform administrator
    When I am on "/main/course_copy/copy_course_session.php"
    Then I can review the session course copy controls without copying resources
