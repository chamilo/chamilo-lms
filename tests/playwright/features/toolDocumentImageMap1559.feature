@common @tools @image-map-1559 @specialcases @specialcase1559 @long-scenario
Feature: Author and render image maps in course documents
  The original editor setting restores authoring without losing existing image maps when disabled.

  Background:
    Given I am a platform administrator
    And I remember the original image map setting
    And I set image map authoring to "true"
    And I am on course "TEMP" homepage
    And I open the image map fixture enrollment for "mmosquera" with status 1
    And I follow "Register" if it is visible
    And I am on course "TEMP" homepage
    And I open the image map fixture enrollment for "acostea" with status 5
    And I follow "Register" if it is visible

  Scenario Outline: Authors manage interactive image areas and learners can follow them
    Given <login>
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    And I prepare the image map document "<title>"
    When I author three image map areas
    Then the image map editor should contain 3 areas
    When I press "Save"
    Then the saved image map document "<title>" should contain 3 areas
    Given I am a student
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    Then the learner can click a resized image map in "<title>"
    Given <login>
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    And I click the "[title='Edit']" icon in the row for "<title>"
    Then the image map editor should contain 3 areas
    When I update and remove image map areas
    Then the image map editor should contain 2 areas
    When I press "Save"
    Then the saved image map document "<title>" should contain 2 areas
    Given I am a platform administrator
    And I set image map authoring to "false"
    Given <login>
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    And I click the "[title='Edit']" icon in the row for "<title>"
    Then image map authoring is unavailable
    And the image map editor should contain 2 areas
    When I press "Save"
    Then the saved image map document "<title>" should contain 2 areas
    Given I am a student
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    Then the learner can click a resized image map in "<title>"
    Given <login>
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    And I click the "[title='Delete']" icon in the row for "<title>"
    And I press "Yes"
    Then I should not see "<title>"

    Examples:
      | login                         | title                       |
      | I am a platform administrator | PW image map admin 1559     |
      | I am a teacher                | PW image map teacher 1559    |
