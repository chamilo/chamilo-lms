@common @admin @lot09c
Feature: Global skill and gradebook associations
  Scenario: The old page opens the scoped Vue listing and the old grid cannot mutate gradebooks
    Given I am a platform administrator
    When I am on "/main/skills/skills_gradebook.php"
    Then I wait for the element "[data-testid='skill-gradebook-list']" to appear
    And I should see the ".app-breadcrumb a[href='/admin/skills']" element
    When I inspect skill and gradebook administration
    Then I should see the "[data-testid='skill-gradebook-page']" element
