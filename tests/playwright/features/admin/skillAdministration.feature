@common @admin @lot09a2
Feature: Skill definition administration
  Scenario: The legacy list opens the Vue administration
    Given I am a platform administrator
    When I am on "/main/skills/skill_list.php"
    Then I wait for the element "[data-testid='skill-definition-list']" to appear
    And I should see the ".app-breadcrumb a[href='/admin/skills']" element

  @slow-scenario
  Scenario: Create and edit temporary skills and disable their direct relationships
    Given I am a platform administrator
    When I manage temporary skill definitions
    Then I should see the "[data-testid='skill-definition-list']" element
