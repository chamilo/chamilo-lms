@common @admin @lot07e
Feature: Mail template administration
  Scenario: A platform administrator can create, edit and delete a mail template
    Given I am a platform administrator
    And I am on "/main/mail_template/list.php?action=add"
    And I wait for the element "[data-testid='template-form']" to appear
    And I fill in "title" with "QA07E mail template"
    And I fill in "email_template" with "<p>QA {{ user.getUsername() }}</p>"
    When I click the "[data-testid='template-save']" element
    Then I wait for the element "[data-testid='template-success']" to appear
    And I should see "QA07E mail template"
    When I click the "a[href$='/edit']" icon in the row for "QA07E mail template"
    And I wait for the element "[data-testid='template-form']" to appear
    Then the field "email_template" should have value "<p>QA {{ user.getUsername() }}</p>"
    When I fill in "title" with "QA07E edited mail template"
    And I click the "[data-testid='template-save']" element
    Then I wait for the element "[data-testid='template-success']" to appear
    And I should see "QA07E edited mail template"
    When I click the "button[data-testid='template-delete']" icon in the row for "QA07E edited mail template"
    And I click the ".p-confirmdialog-accept-button" element
    Then I wait for the element "[data-testid='template-success']" to appear
    And I should not see "QA07E edited mail template"
