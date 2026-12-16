@lot07c
Feature: Specific search field administration
  Scenario: Create, rename and delete a specific search field without changing its code
    Given I am a platform administrator
    When I am on "/main/admin/specific_fields.php"
    Then I can manage a specific search field in Vue

  Scenario: Students cannot manage specific search fields
    Given I am not logged
    And I am a student
    When I am on "/admin/specific-search-fields"
    And I wait for the page to be loaded
    Then the page path should not start with "/admin/specific-search-fields"
    And I should not see the "[data-testid='specific-search-field-add']" element
