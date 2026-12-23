# Non-destructive browser coverage for the stable report IDs added under #4358.
Feature: Report identifiers in the administrative reports catalog
  In order to find each migrated reporting page by a stable identifier
  As a platform administrator
  I need the reports catalog to show unique identifiers and canonical links

  Scenario: Modern reports display their identifiers in the catalog
    Given I am a platform administrator
    And I am on "/main/admin/reports_catalog.php"
    And I wait very long for the page to be loaded
    Then I should see "global_admin_trainers"
    And I should see "global_student_bosses"
    And I should see "global_works_in_session"
    And I should see "course_exams_report"

  Scenario: The role matrix can be opened directly
    Given I am a platform administrator
    And I am on "/admin/reports-catalog?view=matrix"
    And I wait very long for the page to be loaded
    Then I should see "reports.platform"
    And I should not see an error

  Scenario: A legacy permission bookmark retains the selected view
    Given I am a platform administrator
    And I am on "/main/admin/reports_catalog.php?view=permissions"
    And I wait very long for the page to be loaded
    Then I should see "report:viewplatform"
    And I should see "report:viewcourse"
    And I should not see an error

  Scenario: A course report can reopen the context dialog
    Given I am a platform administrator
    And I am on "/admin/reports-catalog?select_report=course_exercise_history"
    And I wait for the element "#report-course-context-select" to appear
    Then I should see the "#report-exercise-context-select" element
    And I should see the "#report-attempt-context-select" element
