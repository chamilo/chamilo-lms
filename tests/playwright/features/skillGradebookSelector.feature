# Read-only checks: no skill or gradebook record is created or updated.
Feature: Searchable gradebook categories in skill forms
  As a platform administrator
  I need to search gradebook categories without changing their stored IDs

  Scenario: Search gradebook categories in create and edit forms
    Given I am a platform administrator
    And I am on "/admin/skill-definitions/create"
    Then I wait for the element "#skill-definition-gradebooks" to appear
    When I click the ".p-multiselect:has(#skill-definition-gradebooks)" element
    Then I wait for the element ".p-multiselect-overlay .p-multiselect-filter" to appear
    When I type "Default" into the ".p-multiselect-overlay .p-multiselect-filter" element
    Then I should see the ".p-multiselect-overlay" element
    And I should not see an error

    # The first editable skill of the list, whatever its id.
    When I am on "/admin/skill-definitions"
    And I wait for the element "a[href^='/admin/skill-definitions/'][href$='/edit']" to appear
    And I click the "a[href^='/admin/skill-definitions/'][href$='/edit']" element
    Then I wait for the element "#skill-definition-gradebooks" to appear
    When I click the ".p-multiselect:has(#skill-definition-gradebooks)" element
    Then I wait for the element ".p-multiselect-overlay .p-multiselect-filter" to appear
    When I type "Default" into the ".p-multiselect-overlay .p-multiselect-filter" element
    Then I should see the ".p-multiselect-overlay" element
    And I should not see an error
