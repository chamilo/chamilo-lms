# The exercise player shows the type of each question next to its number ("Question 1 · Unique answer"),
# and the teacher could hide the question number and title but not that type. The exercise settings now
# have "Hide question type", next to "Hide question title".
#
# Verified live on the Vue exercise tool:
# - the option is a pair of radio buttons named "hideQuestionType", with the values "true" and "false",
#   shown once "Advanced settings" is open, like "resultsDisabled" in toolExerciseListExamMode.feature;
# - the player and the result page write "Question 1 · Unique answer" above the question, in an
#   element with the class exercise-question-label; the checks look for the middle dot, because the label of the type
#   depends on the learner's language (acostea is fr_69 on some dev instances).
#
# Uses its own course HIDETYPE, deleted at the end, for the same reason as toolExerciseListExamMode.feature:
# the shared TEMP course is filled and emptied by other files running in parallel.
@common @tools
Feature: Hide the type of the questions in the exercise player
  In order to keep the format of the questions to myself
  As a teacher
  I want to hide the question type that the exercise player shows to learners

  Scenario: Create the hidden question type course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "HIDETYPE"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    And I am on "/admin/course-list?keyword=HIDETYPE"
    And I wait for the page to be loaded
    Then I should see "HIDETYPE"

  Scenario: Subscribe the learner to the hidden question type course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "HIDETYPE" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And I wait for the page to be loaded
    And I fill in the following:
      | search | acostea |
    And I press "Search"
    And I wait for the page to be loaded
    Then I should see "Costea"
    And I click the "[title='Register']" element
    And I wait for the page to be loaded
    Then I should see "subscribed to the course"

  Scenario: Create a test that hides the question type
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "HIDETYPE" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Create exercise"
    And I wait for the page content to settle
    And I fill in "title" with "Hidden type test"
    And I press "Advanced settings"
    And I check the "hideQuestionType" radio button with "true" value
    And I press "Proceed to questions"
    And I wait for the page content to settle
    Then I should see "0 questions"

  Scenario: Create a test that shows the question type
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "HIDETYPE" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Create exercise"
    And I wait for the page content to settle
    And I fill in "title" with "Shown type test"
    And I press "Proceed to questions"
    And I wait for the page content to settle
    Then I should see "0 questions"

  Scenario Outline: Add a multiple choice question to "<test>"
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "HIDETYPE" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    And I click the "[title='Edit questions']" icon in the row for "<test>"
    And I wait for the page content to settle
    And I follow the question type "Multiple choice"
    And I wait for the page content to settle
    When I fill in "question" with "Question of <test>"
    And I fill in the answer 1 text with "Answer true"
    And I fill in the answer 2 text with "Answer false"
    And I mark answer 1 as correct
    And I fill in "exercise-answer-score-0" with "10"
    And I press "Advanced settings"
    And I fill in tinymce field "exercise-question-description" with "<p>Read the question carefully.</p>"
    And I press "Save the question"
    And I wait for the page content to settle
    Then I should see "Question of <test>"
    And I should not see an error

    Examples:
      | test             |
      | Hidden type test |
      | Shown type test  |

  # A new test is visible to learners from the start: "Default visibility of new tests" is "visible"
  # by default (ResourceDefaultVisibilityHelper). Check it instead of activating it.
  Scenario Outline: "<test>" is visible
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "HIDETYPE" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    Then I wait for the element "tr:has-text('<test>') [title='Deactivate']" to appear

    Examples:
      | test             |
      | Hidden type test |
      | Shown type test  |

  # Checked in the player, then on the result page, which shows the same "Question 1 · Unique answer" label.
  Scenario: The learner does not see the question type when the test hides it
    Given I am a student
    And I wait for the page to be loaded
    And I am on course "HIDETYPE" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Hidden type test"
    And I wait for the page content to settle
    And I start the exercise
    And I wait for the page content to settle
    Then I should see "Question of Hidden type test"
    And the question text should be at least as large as the answers
    And the label of question 1 should not show its type
    When I check the "Answer true" radio button
    And I press "Finish test"
    And I wait for the page content to settle
    Then I should see "Exercise completed"
    And the label of question 1 should not show its type

  Scenario: The learner sees the question type when the test shows it
    Given I am a student
    And I wait for the page to be loaded
    And I am on course "HIDETYPE" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Shown type test"
    And I wait for the page content to settle
    And I start the exercise
    And I wait for the page content to settle
    Then I should see "Question of Shown type test"
    And the question text should be at least as large as the answers
    And the label of question 1 should show its type
    When I check the "Answer true" radio button
    And I press "Finish test"
    And I wait for the page content to settle
    Then I should see "Exercise completed"
    And the label of question 1 should show its type

  Scenario: Delete the hidden question type course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-list?keyword=HIDETYPE"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "HIDETYPE"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "HIDETYPE"
