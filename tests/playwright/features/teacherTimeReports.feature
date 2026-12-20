Feature: Teacher time reports
  Scenario: A platform administrator can open the general report
    Given I am a platform administrator
    And I am on "/admin/teacher-time"
    And I wait for the element "#teacher-time-teacher" to appear
    Then I should see the "#teacher-time-course" element
    And I should see the "#teacher-time-session" element
    And I should see "Time report including all courses and sessions, by teacher"

  Scenario: An old session bookmark opens the session selector
    Given I am a platform administrator
    And I am on "/main/admin/teachers_time_by_session_report.php"
    And I wait for the element "#teacher-time-session" to appear
    Then I should see "Teachers time report by session"
    And I should not see an error
