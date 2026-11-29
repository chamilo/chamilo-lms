Feature: Document template API migration
  The existing Documents interface must create, list, insert and remove a course template using the migrated API.

  @slow-scenario
  Scenario: Create, reuse and remove a document template
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I follow "Documents"
    And I press "New document"
    And I fill in the following:
      | title | B28 template source |
    And I fill in tinymce field "item_content" with "B28 reusable template content"
    And I press "Save"
    Then I should see "B28 template source"
    When I click the "[title='Template options']" icon in the row for "B28 template source"
    Then I should see "Add as a template"
    When I fill in "template_title" with "B28 reusable template"
    And I attach the file "tests/CoreBundle/fixtures/logo.png" to "thumbnail"
    And I press "Save"
    Then I should see "Template created successfully"

    When I press "New document"
    Then I should see "B28 reusable template"
    When I click the ".template-list .template-item:has-text('B28 reusable template')" element
    Then the active tinymce editor should contain "B28 reusable template content"

    Given I am on course "TEMP" homepage
    And I follow "Documents"
    When I click the "[title='Template options']" icon in the row for "B28 template source"
    Then I should see "Template successfully deleted"
    When I click the "[title='Template options']" icon in the row for "B28 template source"
    Then I should see "Add as a template"
    When I press "Cancel"
    And I click the "[title='Delete']" icon in the row for "B28 template source"
    And I press "Yes"
    Then I should not see "B28 template source"
