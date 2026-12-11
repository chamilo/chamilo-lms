@common @tools @settings-geogebra @geogebra @slow-scenario
Feature: Insert public GeoGebra materials in course documents
  The GeoGebra helper must insert only a canonical, sandboxed public material iframe and a fallback link.

  # @slow-scenario: each example logs in up to three times and saves the editor settings,
  # which does not fit the default 90s budget on CI.
  Background:
    Given I am a platform administrator
    And I am on "/admin/settings/editor"
    And I select the value "true" from "form_enabled_insertHtml"
    And I select the value "true" from "form_enable_iframe_inclusion"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I make sure "mmosquera" is subscribed to the current course with status 1
    And I am on course "TEMP" homepage
    And I make sure "acostea" is subscribed to the current course with status 5

  Scenario Outline: Authors create, read, update and delete a GeoGebra document
    Given <login>
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    And I open the GeoGebra document creation form
    And I fill in "title" with "<title>"
    When I attempt to insert an invalid GeoGebra URL
    Then the GeoGebra editor should have no material iframe
    When I insert the GeoGebra material "https://www.geogebra.org/m/sNhPFDEd"
    Then the GeoGebra editor should contain material "sNhPFDEd"
    When I press "Save"
    Then the saved GeoGebra document "<title>" should contain material "sNhPFDEd"
    When I click the "[title='Edit']" icon in the row for "<title>"
    Then the GeoGebra editor should contain material "sNhPFDEd"
    When I fill in tinymce field "item_content" with "Updated material"
    And I insert the GeoGebra material "https://www.geogebra.org/m/hqPTmW83"
    Then the GeoGebra editor should contain material "hqPTmW83"
    When I press "Save"
    Then the saved GeoGebra document "<title>" should contain material "hqPTmW83"
    Given I am a student
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    Then the saved GeoGebra document "<title>" should contain material "hqPTmW83"
    And the learner should not have edit access to the GeoGebra document "<title>"
    Given <login>
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    When I delete the GeoGebra document "<title>"
    Then I should not see "<title>"

    Examples:
      | login                         | title                     |
      | I am a platform administrator | PW GeoGebra admin 2927    |
      | I am a teacher                | PW GeoGebra teacher 2927  |

  Scenario Outline: The toolbar is unavailable when either HTML authoring switch is disabled
    Given I am a platform administrator
    And I am on "/admin/settings/editor"
    And I select the value "false" from "<setting>"
    And I press "Save settings"
    And I wait for the page to be loaded
    And I am on course "TEMP" homepage
    And I follow the course tool "Documents"
    When I open the GeoGebra document creation form
    Then the GeoGebra toolbar should be unavailable and iframes blocked

    Examples:
      | setting                      |
      | form_enable_iframe_inclusion |
      | form_enabled_insertHtml      |
