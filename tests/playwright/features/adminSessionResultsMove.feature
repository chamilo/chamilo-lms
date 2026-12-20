@administration @admin-session-results-move
Feature: Administrative relocation of learner results
  Scenario: Open the modern form without changing tracking data
    Given I am a platform administrator
    When I am on "/main/session/move_users_from_course_to_session.php"
    Then I can review the results move form without relocating results
