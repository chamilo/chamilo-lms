@common @tools @scratch-project
Feature: Grade public Scratch projects as open exercise answers
  Teachers can add a public project example, learners can submit a project URL,
  and reviewers can play the submitted project without interpreting student HTML.

  Scenario: Create a dedicated Scratch course
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "QASCRATCH2908"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    And I am on "/admin/course-list?keyword=QASCRATCH2908"
    And I wait for the page to be loaded
    Then I should see "QASCRATCH2908"

  Scenario: Enroll the learner
    Given I am a platform administrator
    And I am on course "QASCRATCH2908" homepage
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And I wait for the page to be loaded
    And I fill in "search" with "acostea"
    And I press "Search"
    Then I should see "Costea"
    And I click the "[title='Register']" element
    Then I should see "subscribed to the course"

  Scenario: Enroll the teacher
    Given I am a platform administrator
    And I am on course "QASCRATCH2908" homepage
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "[role='tab']:has-text('Teachers')" element
    And the URL should contain "type=1"
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And I wait for the page to be loaded
    And I fill in "search" with "mmosquera"
    And I press "Search"
    Then I should see "Mosquera"
    And I click the "[title='Register']" element
    Then I should see "subscribed to the course"

  Scenario: Create an open question with a Scratch example and reload it
    Given I am a teacher
    And Scratch previews in this browser have HTML "true" and iframe "true"
    And I am on course "QASCRATCH2908" homepage
    And I follow "Tests"
    And I follow "Create exercise"
    And I fill in "title" with "QA2908 Scratch test"
    And I press "Proceed to questions"
    And I follow the question type "Open question"
    And I wait for the page content to settle
    And I fill in "question" with "QA2908 Create a maze"
    And I fill in "exercise-manual-question-score" with "10"
    And I press "Advanced settings"
    And I fill in tinymce field "exercise-question-description" with "<p>Build a maze game.</p><p><a href='https://scratch.mit.edu/projects/104/'>Example project</a></p>"
    Then the Scratch "example" preview should open project "104"
    When I press "Save the question"
    And I wait for the page content to settle
    Then I should see "QA2908 Create a maze"
    And I click the "[title='Edit']" icon in the row for "QA2908 Create a maze"
    And I wait for the page content to settle
    And I press "Advanced settings"
    Then the Scratch "example" preview should open project "104"

  Scenario: The learner submits a plain Scratch URL and not executable HTML
    Given I am a student
    And Scratch previews in this browser have HTML "true" and iframe "true"
    And I am on course "QASCRATCH2908" homepage
    And I follow "Tests"
    And I follow "QA2908 Scratch test"
    And I start the exercise
    And I wait for the page content to settle
    Then the Scratch "example" preview should open project "104"
    And I should see "Share your project on Scratch and paste its public project URL as your answer."
    When I fill in the open answer with "https://scratch.mit.edu.evil.test/projects/105/"
    Then I should not see the "[data-scratch-preview='answer']" element
    When I fill in the open answer with "<iframe src='https://scratch.mit.edu/projects/105/embed'></iframe>"
    Then I should not see the "[data-scratch-preview='answer']" element
    When I fill in the open answer with "A normal open answer remains text."
    Then I should not see the "[data-scratch-preview='answer']" element
    When I fill in the open answer with "https://scratch.mit.edu/projects/105/"
    Then the Scratch "answer" preview should open project "105"
    When I press "Finish test"
    And I wait for the page content to settle
    Then I should see "This answer is pending teacher correction."

  Scenario: The reviewer can play the stored project in both correction views
    Given I am a teacher
    And Scratch previews in this browser have HTML "true" and iframe "true"
    And I am on course "QASCRATCH2908" homepage
    And I follow "Tests"
    And I click the "[title='Results']" icon in the row for "QA2908 Scratch test"
    And I wait for the page content to settle
    And I click the "[title='Grade by question']" element
    And I wait for the page content to settle
    Then the Scratch "answer" preview should open project "105"
    When I follow "Full review"
    And I wait for the page content to settle
    Then I should see "https://scratch.mit.edu/projects/105/"
    And the Scratch "example" preview should open project "104"
    And the Scratch "answer" preview should open project "105"
    When I fill in "Correct score" with "8"
    And I fill in "teacher_comment" with "Improve collision detection."
    And I press "Save correction"
    And I wait for the page content to settle
    Then I should see "Improve collision detection."

  Scenario Outline: Turning off either editor setting preserves the link without embedding
    Given I am a platform administrator
    And Scratch previews in this browser have HTML "<html>" and iframe "<iframe>"
    And I am on course "QASCRATCH2908" homepage
    And I follow "Tests"
    And I click the "[title='Results']" icon in the row for "QA2908 Scratch test"
    And I wait for the page content to settle
    And I click the "[title='Grade by question']" element
    And I wait for the page content to settle
    Then the Scratch "answer" preview should be unavailable

    Examples:
      | html  | iframe |
      | false | true   |
      | true  | false  |

  Scenario: Delete only the dedicated Scratch test course
    Given I am a platform administrator
    And I am on "/admin/course-list?keyword=QASCRATCH2908"
    And I wait for the page to be loaded
    When I click the "[title='Delete']" icon in the row for "QASCRATCH2908"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "QASCRATCH2908"
