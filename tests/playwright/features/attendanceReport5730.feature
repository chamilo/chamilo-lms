Feature: Attendance report feedback and navigation

  Scenario Outline: An authorized editor exports attendance and returns to the list
    Given I am a platform administrator
    And I create an isolated attendance report course
    And I am a <role>
    And I open the isolated attendance report
    When I download the attendance PDF with a pending request
    And the attendance PDF request fails
    And I download the attendance spreadsheet
    And I generate the attendance QR code
    Then I can return to the isolated attendance list
    Given I am a platform administrator
    Then I remove the isolated attendance report course

    Examples:
      | role                   |
      | platform administrator |
      | teacher                |

  Scenario: A learner returns to the list without accessing class exports
    Given I am a platform administrator
    And I create an isolated attendance report course
    And I am a student
    And I open the isolated attendance report
    Then attendance export actions are unavailable to the learner
    And I can return to the isolated attendance list
    Given I am a platform administrator
    Then I remove the isolated attendance report course
