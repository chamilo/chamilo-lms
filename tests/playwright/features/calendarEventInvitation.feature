# An invited user removes the event from their own agenda only: the creator keeps it until they delete it.
# The buttons of the student are targeted by their icon: the interface language of that account is not English.
@common
Feature: Invitation to a personal calendar event
  In order to keep only the events that I want in my agenda
  As a user invited to an event
  I need to remove it from my agenda without deleting it for the others

  @long-scenario
  Scenario: Invite a user, remove the event as that user, then delete it as its creator
    Given I am a platform administrator
    And I resolve the user id for "acostea"
    And I created today the personal event "ZZ Invitation event" and invited the resolved user

    Given I am a student
    And I am on "/resources/ccalendarevent"
    And I wait up to 60 seconds for the element ".fc-event:has-text('ZZ Invitation event')" to appear
    When I click the ".fc-event:has-text('ZZ Invitation event')" element
    Then I should see "Content of ZZ Invitation event"
    And I should not see the ".p-dialog button:has(.mdi-pencil)" element
    When I click the ".p-dialog button:has(.mdi-delete)" element
    And I click the "[role='alertdialog'] [data-pc-name='pcacceptbutton']" element
    Then I wait until I no longer see "ZZ Invitation event"

    Given I am a platform administrator
    And I am on "/resources/ccalendarevent"
    And I wait up to 60 seconds for the element ".fc-event:has-text('ZZ Invitation event')" to appear
    When I click the ".fc-event:has-text('ZZ Invitation event')" element
    And I press "Delete"
    And I press "Yes"
    Then I should not see "ZZ Invitation event"
