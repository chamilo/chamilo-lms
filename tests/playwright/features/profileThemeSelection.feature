# The access rules (setting off, field not changeable, unknown theme) are covered by AccountControllerTest.
@common @settings-userSelectedTheme
Feature: Theme selection in the profile
  A user chooses the theme of the platform on the profile edition page.

  Scenario: An administrator lets the users choose their theme
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=user_selected_theme"
    And I wait for the page to be loaded
    When I select the value "true" from "form_user_selected_theme"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then the field "form_user_selected_theme" should have value "true"

  Scenario Outline: A user selects a theme and goes back to the platform theme
    Given I am logged as "<username>"
    And I am on "/account/edit"
    And I wait for the page to be loaded
    When I select the value "chamilo" from "profile_theme"
    And I press "update_profile"
    And I wait for the page to be loaded
    And I am on "/account/edit"
    And I wait for the page to be loaded
    Then the field "profile_theme" should have value "chamilo"
    And I should see 1 elements "head link[href*='/themes/chamilo/colors.css']"
    When I select "Platform default" from "profile_theme"
    And I press "update_profile"
    And I wait for the page to be loaded
    And I am on "/account/edit"
    And I wait for the page to be loaded
    Then the field "profile_theme" should have value ""
    And I should see 0 elements "head link[href*='/themes/chamilo/colors.css']"

    Examples:
      | username  |
      | acostea   |
      | mmosquera |
