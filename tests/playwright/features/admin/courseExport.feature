@administration @admin-course-export
Feature: Export courses from the modern administration page
  Administrators can export all or selected courses without changing their data.

  Scenario: Export all courses as CSV from the administration menu
    Given I am a platform administrator
    When I am on "/admin/courses"
    And I wait for the element ".item-course-export a[href='/admin/course-export'], a.item-course-export[href='/admin/course-export']" to appear
    And I click the "a[href='/admin/course-export']" element
    And I wait for the element "input[name='file_type']" to appear
    Then I should see the ".app-breadcrumb a[href='/admin/courses']" element
    When I export courses and verify the "csv" file

  Scenario: The old URL opens the modern page and selected XML can be exported
    Given I am a platform administrator
    When I am on "/main/admin/course_export.php"
    And I wait for the element "input[name='file_type']" to appear
    Then the URL should contain "/admin/course-export"
    When I select one available course for export
    And I export courses and verify the "xml" file

  Scenario: Export all courses as Excel
    Given I am a platform administrator
    When I am on "/admin/course-export"
    And I wait for the element "input[name='file_type']" to appear
    And I export courses and verify the "xlsx" file

  Scenario: Reject malformed export selections and cross-site requests
    Given I am a platform administrator
    Then invalid course export requests should be rejected

  Scenario: Students cannot use the export endpoints
    Given I am a student
    When I am on "/admin/course-export"
    And I wait for the page to be loaded
    Then the course export endpoints should deny access
    And I should not see the "button[name='export_courses']" element

  Scenario: Anonymous visitors cannot export courses
    Given I am not logged
    Then the course export endpoints should deny access
