# Recycle bin of the course Documents tool (assets/vue/views/documents/DocumentsList.vue).
#
# - A deleted document leaves the list and goes to the recycle bin of the course, from which it can be
#   restored or permanently deleted. The bin is a panel of the same page, opened by an icon-only button.
# - Folders are used as the test content: they need no fixture file and share the rows' buttons.
# - All confirmations are PrimeVue dialogs with "Yes"/"No" buttons, so nothing navigates: each action is
#   followed by a durable assertion before the next one.
Feature: Document recycle bin
  In order to recover from a deletion
  The teachers should be able to restore or permanently delete deleted documents

  Scenario: Delete a folder and restore it
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I follow "Documents"
    And I wait for the page to be loaded
    Then I press "New folder"
    And I fill in the following:
      | title | Recycle bin restore |
    And I press "Save"
    Then I should see "Recycle bin restore"
    Then I click the "[title='Delete']" icon in the row for "Recycle bin restore"
    And I press "Yes"
    Then I should not see "Recycle bin restore" within 10 seconds
    Then I click the "[title='Recycle bin']" element
    And I should see "Deleted documents can be restored until they are permanently removed."
    And I should see "Recycle bin restore"
    Then I click the "[title='Restore']" icon in the row for "Recycle bin restore"
    And I press "Yes"
    Then I should see "Document restored"
    Then I should see "No deleted documents"
    And I should see "Recycle bin restore"

  Scenario: Delete a folder permanently
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I follow "Documents"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "Recycle bin restore"
    And I press "Yes"
    Then I should not see "Recycle bin restore" within 10 seconds
    Then I click the "[title='Recycle bin']" element
    And I should see "Recycle bin restore"
    Then I click the "[title='Delete permanently']" icon in the row for "Recycle bin restore"
    And I press "Yes"
    Then I should see "Document permanently removed"
    Then I should see "No deleted documents"
    And I should not see "Recycle bin restore" within 10 seconds

  Scenario: A teacher of the course opens the recycle bin
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I make sure "mmosquera" is subscribed to the current course with status 1
    And I am a teacher
    And I am on course "TEMP" homepage
    And I follow "Documents"
    And I wait for the page to be loaded
    Then I click the "[title='Recycle bin']" element
    And I should see "Deleted documents can be restored until they are permanently removed."
    And I should not see an error

  Scenario: A student does not get the recycle bin
    Given I am a student
    And I am on course "TEMP" homepage
    And I follow "Documents"
    And I wait for the page to be loaded
    Then I should not see an icon with title "Recycle bin"
