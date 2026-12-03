@common @tools @select-words
Feature: Select words questions
  Course editors can classify repeated words independently.

  Scenario: Administrator creates, edits and removes a word selection question
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I follow "Tests"
    And I follow "Create exercise"
    And I fill in "title" with "QA2760 word selection"
    And I press "Proceed to questions"
    And I follow the question type "Select words"
    And I wait for the element "#exercise-word-groups" to appear
    And I fill in "question" with "QA2760 identify the nouns"
    And I fill in "word_groups" with "Nouns"
    And I fill in "word_text" with "the cat and cat"
    And I click the "[data-word-group='1']" element
    And I click the "[data-word-id='2']" element
    And I click the "[data-word-id='4']" element
    And I fill in "word_score" with "10"
    When I press "Save the question"
    Then I should see "QA2760 identify the nouns"
    And I click the "[title='Edit']" icon in the row for "QA2760 identify the nouns"
    And I wait for the element "#exercise-word-groups" to appear
    And the field "word_text" should have value "the cat and cat"
    And I should see the "[data-word-id='2'][aria-pressed='true']" element
    And I should see the "[data-word-id='4'][aria-pressed='true']" element
    And I click the "[data-word-id='4']" element
    And I fill in "word_score" with "8"
    And I press "Save the question"
    And I click the "[title='Edit']" icon in the row for "QA2760 identify the nouns"
    And I wait for the element "#exercise-word-groups" to appear
    And the field "word_score" should have value "8"
    And I should see the "[data-word-id='4'][aria-pressed='false']" element
    And I press "Save the question"
    And I click the "[title='Delete']" icon in the row for "QA2760 identify the nouns"
    And I press "Yes"
    Then I should not see "QA2760 identify the nouns"
    And I am on course "TEMP" homepage
    And I follow "Tests"
    And I click the "[title='Delete']" icon in the row for "QA2760 word selection"
    And I press "Yes"
    Then I should not see "QA2760 word selection"
