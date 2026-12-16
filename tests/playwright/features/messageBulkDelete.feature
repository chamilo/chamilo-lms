@common
Feature: Delete selected mailbox copies
  Bulk deletion removes only selected copies and leaves the sender's mailbox intact.

  Scenario: Delete two selected messages and keep an unselected message
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    And I am on "/resources/messages/new?send_to_user=USER_ID" with the resolved user id
    And I wait for the element ".tox-editor-header" to appear
    When I fill in "item_title" with "PW2128 selected A"
    And I fill in the active tinymce editor with "Message body"
    And I press "Send"
    Then I should not see the ".tox-editor-header" element
    Given I am on "/resources/messages/new?send_to_user=USER_ID" with the resolved user id
    And I wait for the element ".tox-editor-header" to appear
    When I fill in "item_title" with "PW2128 selected B"
    And I fill in the active tinymce editor with "Message body"
    And I press "Send"
    Then I should not see the ".tox-editor-header" element
    Given I am on "/resources/messages/new?send_to_user=USER_ID" with the resolved user id
    And I wait for the element ".tox-editor-header" to appear
    When I fill in "item_title" with "PW2128 kept"
    And I fill in the active tinymce editor with "Message body"
    And I press "Send"
    Then I should not see the ".tox-editor-header" element
    Given I am a student
    And I am on "/resources/messages"
    And I wait for the element "td:has-text('PW2128 selected A')" to appear
    And I wait for the element "td:has-text('PW2128 selected B')" to appear
    When I click the "input.p-checkbox-input" icon in the row for "PW2128 selected A"
    And I click the "input.p-checkbox-input" icon in the row for "PW2128 selected B"
    And I click the "[data-testid='delete-selected-messages']" element
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW2128 selected A"
    And I should not see "PW2128 selected B"
    And I wait for the element "td:has-text('PW2128 kept')" to appear
    When I click the "button:has(.mdi-delete)" icon in the row for "PW2128 kept"
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW2128 kept"
    Given I am a platform administrator
    And I am on "/resources/messages"
    And I press "Sent"
    And I wait for the element "td:has-text('PW2128 selected A')" to appear
    And I wait for the element "td:has-text('PW2128 selected B')" to appear
    And I wait for the element "td:has-text('PW2128 kept')" to appear
    When I click the "input.p-checkbox-input" icon in the row for "PW2128 selected A"
    And I click the "input.p-checkbox-input" icon in the row for "PW2128 selected B"
    And I click the "input.p-checkbox-input" icon in the row for "PW2128 kept"
    And I click the "[data-testid='delete-selected-messages']" element
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW2128 selected A"
    And I should not see "PW2128 selected B"
    And I should not see "PW2128 kept"
