@common @admin @lot09a1
Feature: Skill level administration
  Scenario Outline: Legacy skill level administration pages open their Vue replacements
    Given I am a platform administrator
    When I am on "<path>"
    Then I wait for the element "[data-testid='skill-level-list']" to appear
    And I should see the ".app-breadcrumb a[href='/admin/skills']" element

    Examples:
      | path                               |
      | /main/skills/skill.php              |
      | /main/skills/skill_profile.php      |
      | /main/skills/skill_level.php        |

  @slow-scenario
  Scenario: Create, edit, reorder and delete a temporary skill level profile
    Given I am a platform administrator
    When I manage a temporary skill level profile and its levels
    Then I should see the "[data-testid='skill-level-list']" element
