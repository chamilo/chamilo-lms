@administration
Feature: Optional course enrollment when adding a learner
  Background:
    Given I am a platform administrator

  Scenario: An administrator can create a learner and enroll them in an isolated course
    Given I create an isolated course for new user enrollment
    When I create a learner with that course selected in the add-user form
    Then the newly created learner is directly enrolled in the isolated course

  Scenario: Selecting a non-learner role hides the optional enrollment section
    Given I am on "/admin/user-add"
    And I wait up to 10 seconds for the element "#enrollment_courses" to appear
    When I press the multiselect option "Teacher" in "roles"
    Then I should not see the "#enrollment_courses" element
    And I should not see the "#enrollment_sessions" element
