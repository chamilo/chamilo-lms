# Requires gradebook.gradebook_dependency to be enabled.
Feature: Administer gradebook dependencies
  Scenario: The gradebooks page can be searched
    Given I am a platform administrator
    And I am on "/admin/gradebooks"
    And I wait for the element "#gradebook-keyword" to appear
    Then I should see the "#gradebook-keyword" element

  Scenario: The add page opens the form without saving
    Given I am a platform administrator
    And I am on "/admin/gradebooks/add"
    And I wait for the element "#gradebook-title" to appear
    Then I should see the "#gradebook-weight" element
    And I should see the "#gradebook-course" element
    And I should see the "#gradebook-depends" element
