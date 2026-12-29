@admin
Feature: Common files
  The administrators of a URL manage its common files, which are public: the
  page says so. Every logged-in user can insert them from the file manager of
  the editor, but only the administrators can manage them.

  Scenario: An administrator adds and renames a common file, under the public warning
    Given I am a platform administrator
    And I am on "/admin/common-files"
    And wait for the page to be loaded
    Then I should see "These files are public"
    And I should see "No access right protects it."
    When I press "Add a file"
    And I wait up to 20 seconds for the element "#common-file-upload" to appear
    Then I should see "This file will be public"
    When I attach the file "tests/playwright/fixtures/page-background.png" to "common-file-upload"
    And I press "Upload"
    Then I should see "The file has been added"
    When I click the "button[aria-label='Rename']" icon in the row for "page-background"
    And I fill in "common-file-title" with "Playwright common logo"
    And I press "Save"
    Then I should see "Playwright common logo"
    And I should not see an error

  Scenario: A teacher inserts a common file from the file manager of the editor
    Given I am a teacher
    And I am on "/resources/filemanager/personal_list/0?picker=tinymce&cbId=playwright&type=images&tab=commonFiles"
    And wait for the page to be loaded
    Then I should see "Common files"
    And I wait up to 30 seconds for the element "button.common-file" to appear
    And I should see "Playwright common logo"

  Scenario: A teacher cannot manage the common files
    Given I am a teacher
    And I am on "/admin/common-files"
    And wait for the page to be loaded
    Then I should not see "Add a file"

  Scenario: An administrator deletes the common file
    Given I am a platform administrator
    And I am on "/admin/common-files"
    And wait for the page to be loaded
    And I wait up to 30 seconds for the element "text=Playwright common logo" to appear
    When I click the "button[aria-label='Delete']" icon in the row for "Playwright common logo"
    And I click the ".p-confirmdialog-accept-button" element
    Then I should see "Deleted"
    And I should not see "Playwright common logo"
