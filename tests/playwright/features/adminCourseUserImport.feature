@administration @admin-course-user-import
Feature: Administrative course user CSV import
  Scenario: Open the modern importer and preview invalid rows without applying changes
    Given I am a platform administrator
    When I am on "/admin/courses"
    Then I can open the modern course user importer safely

  Scenario: A teacher cannot access the administrative course user importer
    Given I am a teacher
    Then the administrative course user importer denies access
