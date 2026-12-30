# The page only exists while gradebook.gradebook_dependency is enabled; it is off by default.
Feature: Administer gradebook dependencies
  Scenario: Admin enables gradebook dependencies
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=gradebook_dependency"
    And I wait for the page to be loaded
    And I select "Yes" from "form_gradebook_dependency"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then I should not see an error

  Scenario: The old list bookmark opens the searchable gradebooks page
    Given I am a platform administrator
    And I am on "/main/admin/gradebook_list.php"
    And I wait for the element "#gradebook-keyword" to appear
    Then I should see the "#gradebook-keyword" element

  Scenario: The legacy add link opens the form without saving
    Given I am a platform administrator
    And I am on "/main/admin/gradebook_list.php?action=add"
    And I wait for the element "#gradebook-title" to appear
    Then I should see the "#gradebook-weight" element
    And I should see the "#gradebook-course" element
    And I should see the "#gradebook-depends" element

  Scenario: Teardown — restore the gradebook dependency setting
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=gradebook_dependency"
    And I wait for the page to be loaded
    And I select "No" from "form_gradebook_dependency"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then I should not see an error
