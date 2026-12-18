@common @admin @lot08d-contact
Feature: Contact form category administration
  Scenario: Manage a category from the Vue administration
    Given I am a platform administrator
    When I am on "/contact/category/"
    And I create a temporary contact category
    Then I can edit the temporary contact category and reject an invalid email
    And I can open its old detail URL
    And I can delete the temporary contact category

  Scenario: A student cannot read administrative contact category data
    Given I am a student
    Then the contact category administration data is forbidden
