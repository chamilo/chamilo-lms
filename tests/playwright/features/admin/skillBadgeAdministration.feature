@common @admin @lot09d
Feature: Skill badge image administration
  Scenario: Legacy badge links open the modern editor and preserve Badge Studio
    Given I am a platform administrator
    When I am on "/main/skills/skill_badge.php"
    Then I wait for the element "[data-testid='skill-badge-page']" to appear
    When I inspect skill badge administration
    Then I should see the "[data-testid='skill-badge-form']" element
