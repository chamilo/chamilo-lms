# The upload, detail, edition and shared files pages of the personal files have no link in the interface:
# they are opened by URL. The list of files is the starting point of all of them.
Feature: Personal files opened by URL
  In order to manage my own files
  As any user of the platform
  I need to upload, read, edit and delete a personal file

  @long-scenario
  Scenario Outline: A user uploads, reads, edits and deletes a personal file
    Given <role>
    And I am on the personal files page "upload"
    And I wait for the element ".uppy-Dashboard-AddFiles" to appear
    When I attach the file "/public/favicon.ico" to the upload dropzone
    And I click the ".uppy-StatusBar-actionBtn--upload" element
    Then I wait for the element "tbody button:has-text('favicon')" to appear
    And I wait for the element "tbody tr:has-text('favicon') .base-icon .mdi-file-image" to appear

    When I open the "show" page of my personal file "favicon"
    Then I wait for the element "a:has-text('Download file')" to appear
    And I wait for the element "h3:has-text('favicon')" to appear

    When I click the "a[title='Edit']" element
    And I wait for the element "#personal-file-title" to appear
    And the field "personal-file-title" should contain "favicon"
    And I fill in "personal-file-title" with "Renamed personal file"
    And I press "Save"
    Then I wait for the element "h3:has-text('Renamed personal file')" to appear

    When I click the "[title='Delete']" element
    And I press "Yes"
    Then I wait for the element "button:has-text('New folder')" to appear
    And I wait for the page content to settle
    And I should not see "Renamed personal file"

    Examples:
      | role                          |
      | I am a platform administrator |
      | I am a teacher                |
      | I am a student                |

  Scenario Outline: A user opens the list of the files shared with them
    Given <role>
    When I am on the personal files page "shared"
    Then I wait for the element "h3:has-text('Shared files')" to appear
    And I wait for the element "th:has-text('Modified')" to appear
    And I should not see an error

    Examples:
      | role                          |
      | I am a platform administrator |
      | I am a teacher                |
      | I am a student                |
