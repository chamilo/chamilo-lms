@common @tools
Feature: Administrative exercise results export
  Administrators select the course and test to export individual attempt PDFs

  Scenario: Administrative export filters and empty results
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "QA05I6EXPORT"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    Then I should see "QA05I6EXPORT"
    Given I am on course "QA05I6EXPORT" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Create exercise"
    And I wait for the page content to settle
    And I fill in "title" with "QA05I6 Export Test"
    And I press "Proceed to questions"
    And I wait for the page content to settle
    Then I should see "0 questions"
    Given I am on "/admin/exercise-results-export"
    And I wait for the page content to settle
    Then I should see "Export all test results"
    When I select the dropdown option containing "QA05I6EXPORT" in "selected_course"
    And I select the dropdown option containing "QA05I6 Export Test" in "exerciseId"
    And I press "Export"
    Then I should see "No result found for export in this test."
    Given I am on "/admin/course-list?keyword=QA05I6EXPORT"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "QA05I6EXPORT"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "QA05I6EXPORT"

  Scenario: Students cannot open the administrative export form
    Given I am a student
    And I am on "/admin/exercise-results-export"
    And I wait for the page content to settle
    Then I should not see "Export all test results"
