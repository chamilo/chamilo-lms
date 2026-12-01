@common @assignments @gh2924
Feature: Submit several assignment files together
  Scenario: Multiple selected files are uploaded in one request
    Given I am a teacher
    And I am on course "TEMP" homepage
    And I open the GH2924 assignment upload page with multiple files enabled
    When I select two GH2924 assignment files
    Then no GH2924 submission request has been sent yet
    When I submit the GH2924 assignment files
    Then one GH2924 request contains both files
