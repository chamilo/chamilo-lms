# The Surveys tool can export several surveys at once as one workbook with a worksheet per class
# of the course ("Export by class" in the bulk bar of the survey list). The content of the
# workbook (merged headers, question row, member rows, formula neutralisation) is pinned by the
# PHPUnit test SurveyClassPeerExportApiTest; this feature covers the user interaction and the
# access control of the endpoint.
#
# Uses the TEMP course and two surveys of its own (codes CLASSEXPA and CLASSEXPB), deleted at the
# end. The course is TEMP, whose teacher is mmosquera and which acostea is subscribed to.
@common @tools @slow-scenario
Feature: Export several surveys by class
  In order to read the peer evaluations of all the classes of my course
  As a teacher
  I want to export several surveys at once as one workbook with a worksheet per class

  Scenario: Create two surveys
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I click the "[title='Create survey']" element
    And I wait up to 60 seconds for the element "#survey_code" to appear
    And I fill in "survey_code" with "CLASSEXPA"
    And I fill in tinymce field "survey_title" with "Class export A"
    When I click the "button:has-text('Create survey')" element
    Then I wait up to 60 seconds for the element "h1:has-text('Survey questions')" to appear
    When I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I click the "[title='Create survey']" element
    And I wait up to 60 seconds for the element "#survey_code" to appear
    And I fill in "survey_code" with "CLASSEXPB"
    And I fill in tinymce field "survey_title" with "Class export B"
    And I click the "button:has-text('Create survey')" element
    Then I wait up to 60 seconds for the element "h1:has-text('Survey questions')" to appear

  Scenario: The teacher downloads one workbook for the selected surveys
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I wait up to 60 seconds for the element "text=Class export A" to appear
    When I select the survey "Class export A" in the survey list
    And I select the survey "Class export B" in the survey list
    Then I should see "2 surveys selected"
    When I download the file from the labelled link "Export by class"
    Then the downloaded file should be the spreadsheet "Report.xlsx"

  Scenario: A student is refused the export
    Given I am a student
    And I wait for the page to be loaded
    When I am on "/api/survey/reporting/export-by-class.xlsx?cid=3&ids[]=1"
    Then the response status code should be 403

  Scenario: Delete the two surveys
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Surveys"
    And I wait for the page content to settle
    And I wait up to 60 seconds for the element "text=Class export A" to appear
    When I select the survey "Class export A" in the survey list
    And I select the survey "Class export B" in the survey list
    And I press "Delete selected"
    And I press "Yes"
    Then I wait up to 60 seconds for the element ".p-toast-message-success" to appear
    And I should not see "Class export A"
