# A "Hotspot delineation" question compares the learner's polygon with the teacher's one and passes it only when
# the thresholds (minimum overlap, maximum excess, maximum missing) are met. Questions without thresholds give no
# verdict, so the teacher's list of questions says, under the title, that the thresholds need to be set.
#
# The test and its question are created through the question editor API (a delineation needs an image and a drawn
# polygon); the thresholds are then emptied and set again through the answers form of the question, which is where a
# teacher chooses them. A blank choice means "not set", a typed 0 is a real threshold.
#
# Uses its own course DELINEATION, deleted at the end, like toolExerciseHideQuestionType.feature.
@common @tools
Feature: Thresholds of the hotspot delineation questions
  In order to know which delineation questions cannot validate attempts yet
  As a teacher
  I want a warning under the title of the delineation questions whose thresholds are not set

  Scenario: Create the delineation course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "DELINEATION"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    And I am on "/admin/course-list?keyword=DELINEATION"
    And I wait for the page to be loaded
    Then I should see "DELINEATION"

  Scenario: A delineation question with thresholds has no warning
    Given I am a platform administrator
    And I wait for the page to be loaded
    When I create the test "Delineation thresholds" with the delineation question "Outline the lung" in the course "DELINEATION"
    Then the questions list of the test "Delineation thresholds" should not warn about thresholds

  Scenario: Emptying the thresholds in the answers form makes the warning appear
    Given I am a platform administrator
    And I wait for the page to be loaded
    When I open the answers form of the question of the test "Delineation thresholds"
    Then the thresholds of the answers form should be "60", "20" and "30"
    When I choose the thresholds "", "" and "" and save the answers form
    Then the questions list of the test "Delineation thresholds" should say that the thresholds are missing

  Scenario: Setting the thresholds, even zero, makes the warning disappear
    Given I am a platform administrator
    And I wait for the page to be loaded
    When I open the answers form of the question of the test "Delineation thresholds"
    Then the thresholds of the answers form should be "", "" and ""
    When I choose the thresholds "0", "0" and "100" and save the answers form
    Then the questions list of the test "Delineation thresholds" should not warn about thresholds
    When I open the answers form of the question of the test "Delineation thresholds"
    Then the thresholds of the answers form should be "0", "0" and "100"

  Scenario: Learners cannot read the list of questions that carries the warning
    Given I am a student
    And I wait for the page to be loaded
    Then the questions list API of the test "Delineation thresholds" should be refused

  Scenario: Delete the delineation course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-list?keyword=DELINEATION"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "DELINEATION"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "DELINEATION"
