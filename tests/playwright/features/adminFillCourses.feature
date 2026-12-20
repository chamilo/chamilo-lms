# Existing fixture workflow, migrated to the modern enrollment picker.
Feature: Admin fill courses and subscribe users

  Background:
    Given I am a platform administrator

  Scenario: Admin fills courses then subscribes a user to a course with long waits
    Given I am on "/main/admin/filler.php?fill=courses"
    When wait very long for the page to be loaded
    When I am on "/admin/course-enrollment"
    And I select "Warnier Yannick (ywarnier)" in the enrollment picker "enrollment-users"
    And I select "(SOLARSYSTEM) Our solar system" in the enrollment picker "enrollment-courses"
    When I press "Add to the course(s)"
    And I press "Yes"
    Then I should see "The selected users are subscribed to the selected course"
