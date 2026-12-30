@common @tools
Feature: Simple true/false quiz questions
  Course editors can author two fixed choices without opening rich-text answer editors.

  Scenario: Create a dedicated true/false course
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "QATF2998"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    Then I should see "QATF2998"

  Scenario: Subscribe the teacher
    Given I am a platform administrator
    And I am on course "QATF2998" homepage
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "[role='tab']:has-text('Teachers')" element
    And the URL should contain "type=1"
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And the URL should contain "type=1"
    And I wait for the page to be loaded
    And I fill in the following:
      | search | mmosquera |
    And I press "Search"
    Then I should see "Mosquera"
    And I click the "[title='Register']" element
    Then I should see "subscribed to the course"

  Scenario: Admin creates, reads, edits and deletes a simple true/false question
    Given I am a platform administrator
    And I am on course "QATF2998" homepage
    And I follow "Tests"
    And I follow "Create exercise"
    And I fill in "title" with "QA 2998 Admin quiz"
    And I press "Proceed to questions"
    And I follow the question type "True / False"
    And I wait for the element "#exercise-simple-score" to appear
    Then the field "exercise-simple-score" should have value "1"
    And the "simple_correct_answer" radio button with "1" value should be checked
    And I should see "True"
    And I should see "False"
    And I should not see the "textarea[id^='exercise-answer-']" element
    When I fill in "question" with "QA 2998 Admin statement"
    And I check the "simple_correct_answer" radio button with "2" value
    And I fill in "exercise-simple-score" with "3"
    And I fill in "exercise-simple-comment-1" with "False feedback"
    And I press "Save the question"
    Then I should see "QA 2998 Admin statement"
    And I click the "[title='Edit']" icon in the row for "QA 2998 Admin statement"
    And I wait for the element "#exercise-simple-score" to appear
    And the field "exercise-simple-score" should have value "3"
    And the "simple_correct_answer" radio button with "2" value should be checked
    And the field "exercise-simple-comment-1" should have value "False feedback"
    When I check the "simple_correct_answer" radio button with "1" value
    And I press "Save the question"
    Then I should see "QA 2998 Admin statement"
    And I click the "[title='Edit']" icon in the row for "QA 2998 Admin statement"
    And I wait for the element "#exercise-simple-score" to appear
    And the "simple_correct_answer" radio button with "1" value should be checked
    And I press "Save the question"
    And I click the "[title='Delete']" icon in the row for "QA 2998 Admin statement"
    And I press "Yes"
    Then I should not see "QA 2998 Admin statement"
    And I am on course "QATF2998" homepage
    And I follow "Tests"
    And I click the "[title='Delete']" icon in the row for "QA 2998 Admin quiz"
    And I press "Yes"
    Then I should not see "QA 2998 Admin quiz"

  Scenario: Teacher creates, reads, edits and deletes a simple true/false question
    Given I am a teacher
    And I am on course "QATF2998" homepage
    And I follow "Tests"
    And I follow "Create exercise"
    And I fill in "title" with "QA 2998 Teacher quiz"
    And I press "Proceed to questions"
    And I follow the question type "True / False"
    And I wait for the element "#exercise-simple-score" to appear
    Then the field "exercise-simple-score" should have value "1"
    And the "simple_correct_answer" radio button with "1" value should be checked
    And I should see "True"
    And I should see "False"
    And I should not see the "textarea[id^='exercise-answer-']" element
    When I fill in "question" with "QA 2998 Teacher statement"
    And I check the "simple_correct_answer" radio button with "2" value
    And I fill in "exercise-simple-score" with "3"
    And I fill in "exercise-simple-comment-1" with "False feedback"
    And I press "Save the question"
    Then I should see "QA 2998 Teacher statement"
    And I click the "[title='Edit']" icon in the row for "QA 2998 Teacher statement"
    And I wait for the element "#exercise-simple-score" to appear
    And the field "exercise-simple-score" should have value "3"
    And the "simple_correct_answer" radio button with "2" value should be checked
    And the field "exercise-simple-comment-1" should have value "False feedback"
    When I check the "simple_correct_answer" radio button with "1" value
    And I press "Save the question"
    Then I should see "QA 2998 Teacher statement"
    And I click the "[title='Edit']" icon in the row for "QA 2998 Teacher statement"
    And I wait for the element "#exercise-simple-score" to appear
    And the "simple_correct_answer" radio button with "1" value should be checked
    And I press "Save the question"
    And I click the "[title='Delete']" icon in the row for "QA 2998 Teacher statement"
    And I press "Yes"
    Then I should not see "QA 2998 Teacher statement"
    And I am on course "QATF2998" homepage
    And I follow "Tests"
    And I click the "[title='Delete']" icon in the row for "QA 2998 Teacher quiz"
    And I press "Yes"
    Then I should not see "QA 2998 Teacher quiz"

  Scenario: Delete the dedicated course
    Given I am a platform administrator
    And I am on "/admin/course-list?keyword=QATF2998"
    And I wait for the page to be loaded
    And I click the "[title='Delete']" icon in the row for "QATF2998"
    And I press "Yes"
    Then I should not see "QATF2998"
