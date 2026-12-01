@common @tools
Feature: Select multiple exercise questions and learning path exercises
  Teachers should be able to remove selected questions and add several exercises to a learning path.

  @slow-scenario
  Scenario: Bulk remove questions and add exercises in one operation
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Create exercise"
    And I wait for the page content to settle
    And I fill in "title" with "GH2972 Bulk A"
    And I press "Proceed to questions"
    And I wait for the page content to settle
    And I follow the question type "Open question"
    And I wait for the page content to settle
    And I fill in "question" with "GH2972 A question 1"
    And I fill in "exercise-manual-question-score" with "10"
    And I press "Save the question"
    And I wait for the page content to settle
    Then I should see "GH2972 A question 1"
    And I follow the question type "Open question"
    And I wait for the page content to settle
    And I fill in "question" with "GH2972 A question 2"
    And I fill in "exercise-manual-question-score" with "10"
    And I press "Save the question"
    And I wait for the page content to settle
    Then I should see "GH2972 A question 2"
    And I follow the question type "Open question"
    And I wait for the page content to settle
    And I fill in "question" with "GH2972 A question 3"
    And I fill in "exercise-manual-question-score" with "10"
    And I press "Save the question"
    And I wait for the page content to settle
    Then I should see "GH2972 A question 3"
    When I click the "input[aria-label='Select: GH2972 A question 1']" element
    And I click the "input[aria-label='Select: GH2972 A question 2']" element
    And I press "Delete selected"
    And I press "Yes"
    And I wait for the page content to settle
    Then I should not see "GH2972 A question 1"
    And I should not see "GH2972 A question 2"
    And I should see "GH2972 A question 3"
    And I am on course "TEMP" homepage
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Create exercise"
    And I wait for the page content to settle
    And I fill in "title" with "GH2972 Bulk B"
    And I press "Proceed to questions"
    And I wait for the page content to settle
    And I follow the question type "Open question"
    And I wait for the page content to settle
    And I fill in "question" with "GH2972 B question 1"
    And I fill in "exercise-manual-question-score" with "10"
    And I press "Save the question"
    And I wait for the page content to settle
    Then I should see "GH2972 B question 1"

    Given I am on "/main/lp/lp_controller.php?cid=3&action=add_lp"
    And I wait for the page content to settle
    And I fill in "Learning path name" with "GH2972 Bulk LP"
    And I press "Continue"
    And I wait for the page content to settle
    And I click the "button[title='Tests']" element
    And I wait for the page content to settle
    And I click the "input[aria-label='Select: GH2972 Bulk A']" element
    And I click the "input[aria-label='Select: GH2972 Bulk B']" element
    And I press "Add"
    And I wait for the page content to settle
    Then I should see "Added: 2 / 2"
    And I should see the "button:has(span.font-semibold):has-text('GH2972 Bulk A')" element
    And I should see the "button:has(span.font-semibold):has-text('GH2972 Bulk B')" element

    Given I am on "/main/lp/lp_controller.php?cid=3&action=list"
    And I wait for the page content to settle
    And I click the ".lp-panel__action-buttons button[title='More actions']" icon in the LP panel for "GH2972 Bulk LP"
    And I follow "Delete"
    And I press "Yes"
    And I wait for the page content to settle
    Then I should not see "GH2972 Bulk LP"

    When I am on course "TEMP" homepage
    And I follow "Tests"
    And I wait for the page content to settle
    And I click the "[title='Delete']" icon in the row for "GH2972 Bulk A"
    And I press "Yes"
    And I wait for the page content to settle
    Then I should not see "GH2972 Bulk A"
    And I click the "[title='Delete']" icon in the row for "GH2972 Bulk B"
    And I press "Yes"
    And I wait for the page content to settle
    Then I should not see "GH2972 Bulk B"
