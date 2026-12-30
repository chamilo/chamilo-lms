@lot08a
Feature: System Announcements
  Scenario: Create, edit and delete a system announcement without sending mail
    Given I am a platform administrator
    And I am on "/main/admin/system_announcements.php?action=add"
    And I wait for the element "[data-testid='announcement-form']" to appear
    When I fill in "title" with "Announcement system test"
    And I fill in tinymce field "content" with "Announcement system description"
    And I check "announcement-role-ROLE_INVITEE"
    And I click the "[data-testid='announcement-save']" element
    Then I wait for the element "[data-testid='announcement-success']" to appear
    And I should see "Announcement system test"
    When I click the "a[href*='/edit']" icon in the row for "Announcement system test"
    And I wait for the element "[data-testid='announcement-form']" to appear
    Then the field "title" should have value "Announcement system test"
    When I fill in "title" with "Announcement system test updated"
    And I click the "[data-testid='announcement-save']" element
    Then I wait for the element "[data-testid='announcement-success']" to appear
    And I should see "Announcement system test updated"
    When I click the "[data-testid='announcement-delete']" icon in the row for "Announcement system test updated"
    And I click the ".p-confirmdialog-accept-button" element
    Then I wait for the element "[data-testid='announcement-success']" to appear
    And I should not see "Announcement system test updated"

  Scenario: Learners cannot access the portal news administration form
    Given I am a student
    And I am on "/admin/system-announcements/create"
    And I wait for the page to be loaded
    Then I should not see the "[data-testid='announcement-form']" element
