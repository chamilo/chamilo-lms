# The confirm button is targeted by its PrimeVue section, and the buttons of the student by their icon: the
# interface language of the student account is not English.
@common
Feature: Reply to a message and add it to the calendar
  In order to act on a message that I received
  As a user of the platform
  I need to reply to it and to create an event from it

  @long-scenario
  Scenario: Reply to a message, create an event from it, then delete everything
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    And I am on "/resources/messages/new?send_to_user=USER_ID" with the resolved user id
    And I wait for the element ".tox-editor-header" to appear
    When I fill in "item_title" with "PW5377 meeting"
    And I fill in the active tinymce editor with "Body of the original message"
    And I press "Send"
    Then I should not see the ".tox-editor-header" element

    Given I am a student
    And I am on "/resources/messages"
    When I click the "a:has-text('PW5377 meeting')" element
    And I click the "button:has(.mdi-reply)" element
    Then the field "item_title" should contain "PW5377 meeting"
    And the active tinymce editor should contain "Body of the original message"
    When I click the "button:has(.mdi-plus):not([disabled])" element
    Then I wait for the element ".p-datatable td:has-text('PW5377 meeting')" to appear

    When I click the "a:has-text('PW5377 meeting')" element
    And I click the "button:has(.mdi-calendar-plus)" element
    Then the field "Title" should contain "PW5377 meeting"
    When I click the "#calendar-start-date" element
    And I click the ".p-datepicker-panel .p-datepicker-today .p-datepicker-day" element
    And I close the date picker
    And I click the "#calendar-end-date" element
    And I click the ".p-datepicker-panel .p-datepicker-today .p-datepicker-day" element
    And I close the date picker
    And I click the "button:has(.mdi-plus):not([disabled])" element
    Then I wait up to 60 seconds for the element ".p-toast-message-success:has-text('PW5377 meeting')" to appear
    And I wait up to 60 seconds for the element ".fc-event:has-text('PW5377 meeting')" to appear
    When I click the ".fc-event:has-text('PW5377 meeting')" element
    And I click the ".p-dialog button:has(.mdi-delete)" element
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW5377 meeting"

    Given I am on "/resources/messages"
    When I click the "button:has(.mdi-delete)" icon in the row for "PW5377 meeting"
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW5377 meeting"
    When I click the ".p-datatable-header .flex-wrap button:nth-child(3)" element
    And I click the "button:has(.mdi-delete)" icon in the row for "PW5377 meeting"
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW5377 meeting"

    Given I am a platform administrator
    And I am on "/resources/messages"
    When I click the "button:has(.mdi-delete)" icon in the row for "PW5377 meeting"
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW5377 meeting"
    When I press "Sent"
    And I click the "button:has(.mdi-delete)" icon in the row for "PW5377 meeting"
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "PW5377 meeting"
