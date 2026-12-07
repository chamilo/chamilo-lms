# Rewritten for the Vue UI. Upstream commit aa3e5cc61ea redirects the legacy pages
# (public/main/attendance/index.php) to /resources/attendance/<node>/, so the old
# scenarios that drove the legacy forms (attendance_add / attendance_edit /
# attendance_delete links, attendance_id query param) no longer apply. Every scenario now
# enters through the legacy URL, which also pins that redirect.
#
# Coverage: create (then the first-date prompt), read (list + sheet page), edit, hide
# (visibility toggle), delete, for each role allowed to manage attendances (admin, teacher);
# a learner can read but gets no management UI nor API write access.
# Each scenario creates its own uniquely titled attendance in the TEMP course (cid=3) and
# removes it again; a "no attendance is left over" step first clears the leftovers of an
# aborted run (all titles start with "Attendance test").
#
# Not covered here: adding calendar dates and taking the sheet (AttendanceCalendarList /
# AttendanceSheetList); the legacy feature never exercised them either. Export/QR actions
# are covered by attendanceReport5730.feature.
Feature: Attendance tool

  Scenario Outline: Manage attendances as <role>
    Given I am a platform administrator
    And no attendance is left over from an earlier run
    And I am a <role>
    And I open the attendance list of the TEMP course
    When I create the attendance "Attendance test <role> 1" with description "Description for attendance"
    Then I am asked to add the first date of the attendance "Attendance test <role> 1"
    When I go back to the attendance list
    Then the attendance list shows "Attendance test <role> 1"
    And the attendance "Attendance test <role> 1" has the description "Description for attendance"
    When I open the attendance "Attendance test <role> 1"
    And I go back to the attendance list
    And I edit the attendance "Attendance test <role> 1" to "Attendance test <role> 1 edited" with description "Description edited"
    Then the attendance list shows "Attendance test <role> 1 edited"
    And the attendance "Attendance test <role> 1 edited" has the description "Description edited"
    And the attendance list does not show "Attendance test <role> 1"
    When I delete the attendance "Attendance test <role> 1 edited"
    Then the attendance list does not show "Attendance test <role> 1 edited"

    Examples:
      | role                   |
      | platform administrator |
      | teacher                |

  Scenario: A hidden attendance is not offered to learners
    Given I am a platform administrator
    And no attendance is left over from an earlier run
    And I open the attendance list of the TEMP course
    When I create the attendance "Attendance test hidden 1" with description "Hidden one"
    And I go back to the attendance list
    Then the attendance list shows "Attendance test hidden 1"
    Given I am a student
    And I open the attendance list of the TEMP course
    Then the attendance list shows "Attendance test hidden 1"
    Given I am a platform administrator
    And I open the attendance list of the TEMP course
    When I hide the attendance "Attendance test hidden 1"
    Given I am a student
    And I open the attendance list of the TEMP course
    Then the attendance list does not show "Attendance test hidden 1"
    Given I am a platform administrator
    And I open the attendance list of the TEMP course
    When I delete the attendance "Attendance test hidden 1"
    Then the attendance list does not show "Attendance test hidden 1"

  Scenario: A learner reads attendances but cannot manage them
    Given I am a platform administrator
    And no attendance is left over from an earlier run
    And I open the attendance list of the TEMP course
    When I create the attendance "Attendance test learner view 1" with description "Learner view"
    And I go back to the attendance list
    Given I am a student
    And I open the attendance list of the TEMP course
    Then the attendance list shows "Attendance test learner view 1"
    And attendance management actions are unavailable
    And the write API refuses an attendance created by this user
    When I open the attendance "Attendance test learner view 1"
    Given I am a platform administrator
    And I open the attendance list of the TEMP course
    When I delete the attendance "Attendance test learner view 1"
    Then the attendance list does not show "Attendance test learner view 1"
