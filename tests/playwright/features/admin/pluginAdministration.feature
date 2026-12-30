@common @admin @lot07d
Feature: Central plugin administration
  Scenario: The legacy plugin catalog opens the Vue administration
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Plugins"
    And I wait for the element "[data-testid='plugin-admin-list']" to appear
    And I should see the "[data-testid='plugin-tab-included'][aria-pressed='true']" element
    When I click the "[data-testid='plugin-tab-all']" element
    And I fill in "plugin-admin-search" with "HelloWorld"
    Then I should see "HelloWorld"
    When I fill in "plugin-admin-search" with "Slack"
    Then I should see "Slack"

  Scenario: The legacy regions page opens the Vue administration
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Regions"
    Then I wait for the element "[data-testid='plugin-region-list']" to appear
