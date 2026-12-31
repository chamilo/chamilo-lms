@settings-relativeSessionAnnouncement
Feature: Enrollment-relative session announcements
  @slow-scenario
  Scenario: Manage a welcome announcement in a duration session
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=allow_scheduled_announcements"
    And I wait for the page to be loaded
    When I select "Yes" from "form_allow_scheduled_announcements"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on "/admin/session-add"
    And I wait for the page to be loaded
    And I wait for the element "#title" to appear
    And I fill in the following:
      | title | QA Relative Announcement Session |
    And I replace the session tutors with "jmontoya"
    And I click the ".advanced-settings__toggle:has(.mdi-chevron-right)" element if it is present
    And I click the "label[for='access-1']" element
    And I fill in the following:
      | duration | 30 |
    And I press "session_add_submit"
    And I wait for the page to be loaded
    And I choose "TEMP" in the session enrollment list
    And I press "session_enrollment_submit"
    And I wait for the page to be loaded
    And I am on "/admin/session-list?keyword=QA+Relative+Announcement+Session"
    And I follow "QA Relative Announcement Session"
    And I wait for the page to be loaded
    And I follow "Scheduled announcements"
    Then I should see "Scheduled announcements"
    When I press "Add"
    And I fill in the following:
      | delay_days | 0 |
      | subject | QA welcome announcement |
    And I fill in tinymce field "message" with "Welcome to your session"
    And I press "Save"
    Then I should see "QA welcome announcement"
    When I click the ".mdi-pencil" icon in the row for "QA welcome announcement"
    And I fill in the following:
      | subject | QA welcome updated |
    And I press "Save"
    Then I should see "QA welcome updated"
    When I click the ".mdi-delete" icon in the row for "QA welcome updated"
    And I press "Yes"
    Then I should not see "QA welcome updated"
    And I should not see an error
    And I am on "/admin/session-list?keyword=QA+Relative+Announcement+Session"
    And I wait for the page to be loaded
    When I click the ".mdi-delete" icon in the row for "QA Relative Announcement Session"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "QA Relative Announcement Session"
