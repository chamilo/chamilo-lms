# The legacy page (public/main/attendance/index.php) redirects to the Vue view
# (assets/vue/router/attendance.js), so every scenario enters through the legacy
# URL to keep that redirect covered too.
#
# - The row actions are icon-only BaseButtons: they are targeted by their
#   aria-label inside the attendance's own row, never by position.
# - The edit form loads its data after mounting: the title must hold its loaded
#   value before it is overwritten, or the load would replace the typed text.
# - Delete is the tool's soft delete (c_attendance.active = 2), as in the legacy
#   tool: the row leaves the list but stays in the table.
Feature: Attendance tool

  Background:
    Given I am a platform administrator

  Scenario: Create an attendance
    Given I am on "/main/attendance/index.php?cid=3"
    And I wait up to 30 seconds for the element "button[name='add-attendance']" to appear
    When I press "Add attendance"
    And I wait up to 30 seconds for the element "#attendance_title" to appear
    And I fill in the following:
      | title | Attendance PW Alpha |
    And I fill in tinymce field "attendance_description" with "Description for attendance PW"
    And I press "Save"
    And I wait for the URL to contain "/calendar/create"
    Then I should see "Add attendance date"
    And I should see "Attendance PW Alpha"

  Scenario: Read an attendance
    Given I am on "/main/attendance/index.php?cid=3"
    And I wait up to 30 seconds for the element "button[name='add-attendance']" to appear
    Then I should see "Attendance PW Alpha"
    And the row for "Attendance PW Alpha" should contain "Description for attendance PW"
    When I follow "Attendance PW Alpha"
    And I wait for the URL to contain "/sheet-list"
    Then I should see "Go to calendar"

  Scenario: Edit an attendance
    Given I am on "/main/attendance/index.php?cid=3"
    And I wait up to 30 seconds for the element "button[name='add-attendance']" to appear
    When I click the "button[aria-label='Edit']" icon in the row for "Attendance PW Alpha"
    And I wait for the URL to contain "/edit/"
    Then the field "title" should have value "Attendance PW Alpha"
    When I fill in the following:
      | title | Attendance PW Beta |
    And I fill in tinymce field "attendance_description" with "Description edited PW"
    And I press "Save"
    And I wait up to 30 seconds for the element "button[name='add-attendance']" to appear
    Then I should see "Attendance PW Beta"
    And the row for "Attendance PW Beta" should contain "Description edited PW"
    And I should not see "Attendance PW Alpha"

  Scenario: Delete an attendance
    Given I am on "/main/attendance/index.php?cid=3"
    And I wait up to 30 seconds for the element "button[name='add-attendance']" to appear
    When I click the "button[aria-label='Delete']" icon in the row for "Attendance PW Beta"
    And I press "Yes"
    Then I wait until I no longer see "Attendance PW Beta"
    And I should not see "Attendance PW Beta"
