@common @lot09d
Feature: Skill ranking navigation
  Scenario: An administrator can return to skill administration
    Given I am a platform administrator
    When I am on "/skill/ranking"
    Then I should see the ".app-breadcrumb a[href='/admin']" element
    And I should see the ".app-breadcrumb a[href='/admin/skills']" element

  Scenario: A student can return home without administration links
    Given I am a student
    When I am on "/skill/ranking"
    Then I should see the ".app-breadcrumb a[href='/home']" element
    And I should not see the ".app-breadcrumb a[href='/admin']" element
    And I should not see the ".app-breadcrumb a[href='/admin/skills']" element
