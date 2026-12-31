Feature: Export platform users from the modern administration page
  Only platform administrators may export personal data in the supported formats.

  Scenario: Export all users as CSV with and without column names
    Given I am a platform administrator
    When I am on "/admin/users"
    And I wait for the element ".item-user-export" to appear
    And I follow "Export users list"
    And I wait for the element "input[name='file_type']" to appear
    Then I should see the ".app-breadcrumb a[href='/admin/users']" element
    And I wait for the element "#course_code" to appear
    And I wait for the element "#course_session" to appear
    When I check "addcsvheader"
    And I export users and verify the "csv" file with headers
    And I check "addlastlogin"
    And I export users and verify the "csv" file with headers
    And I uncheck "addlastlogin"
    And I uncheck "addcsvheader"
    And I export users and verify the "csv" file without headers

  Scenario: The old URL opens the modern page and XML can be exported
    Given I am a platform administrator
    When I am on "/main/admin/user_export.php"
    And I wait for the element "input[name='file_type']" to appear
    Then the URL should contain "/admin/user-export"
    When I check the "file_type" radio button with "xml" value
    And I export users and verify the "xml" file with headers
    And I check "addlastlogin"
    And I export users and verify the "xml" file with headers

  Scenario: Export users of a course as Excel
    Given I am a platform administrator
    When I am on "/admin/user-export"
    And I wait for the element "#course_code" to appear
    And I wait for the element "#course_session" to appear
    And I check the "file_type" radio button with "xlsx" value
    And I select the dropdown option containing "TEMP -" in "course_code"
    And I check "addcsvheader"
    And I export users and verify the "xlsx" file with headers

  @slow-scenario
  Scenario: Create a temporary session and export users of its course
    Given I am a platform administrator
    And I am on "/admin/session-list?keyword=QA+User+Export+01A"
    And I delete the session "QA User Export 01A" if present
    And I am on "/admin/session-add"
    And I wait for the page to be loaded
    And I wait for the element "#title" to appear
    When I fill in the following:
      | title | QA User Export 01A |
    And I replace the session tutors with "jmontoya"
    And I press "session_add_submit"
    And I wait for the page to be loaded
    Then I should see "Add courses to this session"
    And I choose "TEMP" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    Then I should see "Subscribe users to this session"
    And I choose "acostea" in the session enrollment list
    And I press "session_enrollment_submit"
    And wait very long for the page to be loaded
    And I am on "/admin/user-export"
    And I wait for the element "#course_code" to appear
    And I wait for the element "#course_session" to appear
    And I select the dropdown option containing "TEMP -" in "course_code"
    And I select the dropdown option containing "(QA User Export 01A)" in "course_session"
    And I check "addcsvheader"
    And I export users and verify the "csv" file with headers
    Then the downloaded file should contain "acostea"

  Scenario: Delete the temporary session
    Given I am a platform administrator
    And I am on "/admin/session-list?keyword=QA+User+Export+01A"
    And I delete the session "QA User Export 01A" if present

  Scenario: Students cannot view or use the export endpoint
    Given I am a student
    When I am on "/admin/user-export"
    And I wait for the page to be loaded
    Then the user export endpoints should deny access
    And the page path should not start with "/admin/user-export"

  Scenario: Session administrators cannot export all platform users
    Given I am logged as "amaurichard"
    When I am on "/admin/user-export"
    And I wait for the page to be loaded
    Then the user export endpoints should deny access

  Scenario: Reject invalid export options
    Given I am a platform administrator
    Then invalid user export requests should be rejected

  Scenario: Anonymous visitors cannot export users
    Given I am not logged
    Then the user export endpoints should deny access
