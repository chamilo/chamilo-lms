Feature: Data exchanges with third parties (GDPR)
  In order to record which personal data was sent to a third party
  As an administrator
  I need to find any user of the platform, not only the first ones of the list

  # The GDPR features are disabled by default.
  @slow-scenario
  Scenario: Record a data exchange for one user, change its users and delete it
    Given I am a platform administrator
    And I am on "/admin/settings/privacy"
    And I wait for the page to be loaded
    And I select the value "false" from "form_disable_gdpr"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on "/admin/gdpr/third-parties"
    And I wait up to 30 seconds for the element "button:has-text('Add third party')" to appear
    When I press "Add third party"
    And I fill in "title" with "Playwright third party"
    And I check "dataExchangeParty"
    And I press "Save"
    And I wait up to 30 seconds for the element "tr:has-text('Playwright third party') button:has-text('Send data')" to appear
    And I click the "button:has-text('Send data')" icon in the row for "Playwright third party"
    And I wait up to 30 seconds for the element "button:has-text('Add exchange')" to appear
    When I click the "button:has-text('Add exchange')" element
    And I fill in the active tinymce editor with "Exchange created by Playwright"
    And I uncheck "allUsers"
    And I type "acostea" into the "#selectedUsers" element
    And I wait up to 30 seconds for the element ".p-autocomplete-option:has-text('Costea')" to appear
    And I click the ".p-autocomplete-option:has-text('Costea')" element
    And I press "Save"
    Then I should see "Data exchange successfully saved"
    And the row for "Playwright third party" should contain "Costea"

    When I click the "button:has-text('Edit')" icon in the row for "Playwright third party"
    And I wait up to 30 seconds for the element ".p-autocomplete-chip-item:has-text('Costea')" to appear
    And I type "mmosquera" into the "#selectedUsers" element
    And I wait up to 30 seconds for the element ".p-autocomplete-option:has-text('Mosquera')" to appear
    And I click the ".p-autocomplete-option:has-text('Mosquera')" element
    And I press "Save"
    Then I should see "Data exchange updated successfully."
    And the row for "Playwright third party" should contain "Mosquera"
    And the row for "Playwright third party" should contain "Costea"

    When I click the "button:has-text('Delete')" icon in the row for "Playwright third party"
    And I click the ".p-dialog button:has-text('Delete')" element
    And I wait until I no longer see "Costea"
    And I am on "/admin/gdpr/third-parties"
    And I wait up to 30 seconds for the element "tr:has-text('Playwright third party')" to appear
    And I click the "button:has-text('Delete')" icon in the row for "Playwright third party"
    And I click the ".p-dialog button:has-text('Delete')" element
    Then I wait until I no longer see "Playwright third party"
    And I am on "/admin/settings/privacy"
    And I wait for the page to be loaded
    And I select the value "true" from "form_disable_gdpr"
    And I press "Save settings"
    And I wait for the page to be loaded

  Scenario: Only an administrator sees the data exchanges
    Given I am a teacher
    And I am on "/admin/gdpr/third-parties"
    And I wait for the page to be loaded
    Then I should not see "Add third party"
