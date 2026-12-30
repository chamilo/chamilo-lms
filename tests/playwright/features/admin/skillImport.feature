@common @admin @lot09b
Feature: Skill CSV import
  Scenario: Preview a valid hierarchy and reject an invalid hierarchy without writing
    Given I am a platform administrator
    When I am on "/main/skills/skills_import.php"
    Then I wait for the element "[data-testid='skill-import-page']" to appear
    And I should see the ".app-breadcrumb a[href='/admin/skill-definitions']" element
    When I preview skill CSV files without importing
    Then I should see the "[data-testid='skill-import-error']" element

  @slow-scenario
  Scenario: Import new skills and retain the hierarchy
    Given I am a platform administrator
    When I am on "/admin/skill-import"
    Then I wait for the element "[data-testid='skill-import-page']" to appear
    When I import temporary skills from a CSV file
    Then I should see the "[data-testid='skill-import-result']" element
