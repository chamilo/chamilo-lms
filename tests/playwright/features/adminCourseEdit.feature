@administration @admin-course-edit @admin-course-information
Feature: Independent administrative course editing

  Scenario: Edit a synthetic course without modifying the other general fields
    Given I am a platform administrator
    When I open a new synthetic course in the administrative editor
    Then the administrative editor preserves other fields when I edit the title
    And the administrative editor rejects a stale title change
    And the administrative course information opens from the editor and course list
