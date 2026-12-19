# Requires gradebook.gradebook_dependency to be enabled.
Feature: Administer gradebook dependencies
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
