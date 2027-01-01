# The access rules (settings off, hidden and read-only fields, unsafe HTML) are covered by AccountControllerTest.
@common @settings-profileSections
Feature: Portfolio, extra fields and unsubscription in the profile
  A user completes the profile with the portfolio texts and the tags, and finds the page to unsubscribe.

  Scenario: An administrator enables the portfolio, the unsubscription and the tag field
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=extended_profile"
    And I wait for the page to be loaded
    When I select the value "true" from "form_extended_profile"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then the field "form_extended_profile" should have value "true"
    When I am on "/admin/settings/search_settings?keyword=platform_unsubscribe_allowed"
    And I wait for the page to be loaded
    And I select the value "true" from "form_platform_unsubscribe_allowed"
    And I press "Save settings"
    And I wait for the page to be loaded
    Then the field "form_platform_unsubscribe_allowed" should have value "true"
    When I configure the following user extra fields:
      | action | variable | name | visibleToSelf | changeable |
      | edit   | tags     | Tags | yes           | yes        |

  Scenario Outline: A user writes a portfolio text, then empties it
    Given I am logged as "<username>"
    And I am on "/account/edit"
    And I wait for the page to be loaded
    When I fill in editor field "profile_teach" with "<p>I can teach <strong>chess</strong></p>"
    And I press "update_profile"
    And I wait for the page to be loaded
    And I am on "/account/edit"
    And I wait for the page to be loaded
    Then the field "profile_teach" should contain "<strong>chess</strong>"
    When I fill in editor field "profile_teach" with ""
    And I press "update_profile"
    And I wait for the page to be loaded
    And I am on "/account/edit"
    And I wait for the page to be loaded
    Then the field "profile_teach" should have value ""

    Examples:
      | username  |
      | acostea   |
      | mmosquera |

  Scenario Outline: A user adds a tag, then removes it
    Given I am logged as "<username>"
    And I am on "/account/edit"
    And I wait for the page to be loaded
    When I select "qa-chess" from the ajax select "profile_extra_fields_tags"
    And I press "update_profile"
    And I wait for the page to be loaded
    And I am on "/account/edit"
    And I wait for the page to be loaded
    Then I should see 1 elements ".select2-selection__choice[title='qa-chess']"
    When I click the ".select2-selection__choice[title='qa-chess'] .select2-selection__choice__remove" element
    And I press "update_profile"
    And I wait for the page to be loaded
    And I am on "/account/edit"
    And I wait for the page to be loaded
    Then I should see 1 elements ".select2-selection"
    And I should see 0 elements ".select2-selection__choice"

    Examples:
      | username  |
      | acostea   |
      | mmosquera |

  Scenario Outline: A user opens the page to unsubscribe
    Given I am logged as "<username>"
    And I am on "/account/edit"
    And I wait for the page to be loaded
    When I click the "a[href='/main/auth/unsubscribe_account.php']" element
    And I wait for the page to be loaded
    Then the URL should contain "/main/auth/unsubscribe_account.php"
    And I should see the "button[name='submit']" element

    Examples:
      | username  |
      | acostea   |
      | mmosquera |

  # The field of the installation is used, because a tag field that had a tag cannot be deleted.
  Scenario: The administrator hides the tag field again
    Given I am a platform administrator
    When I configure the following user extra fields:
      | action | variable | name | visibleToSelf | changeable |
      | edit   | tags     | Tags | no            | no         |
