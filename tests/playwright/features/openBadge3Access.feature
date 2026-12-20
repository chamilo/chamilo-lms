Feature: Open Badges 3.0 access boundaries
  Scenario: Administrator can open the issuer management view
    Given I am a platform administrator
    And I am on "/admin/open-badges3"
    Then I should see "Open Badges 3.0"

  Scenario: Student cannot access issuer administration data
    Given I am a student
    Then the Open Badges administration API should deny access

  Scenario: Anonymous visitor cannot download private credentials
    Given I am not logged
    Then the Open Badges private credential API should deny access
