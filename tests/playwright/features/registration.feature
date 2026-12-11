# The public registration form is the Vue page served at /register
# (RegistrationController + assets/vue/views/auth/RegisterForm.vue). It replaced
# public/main/auth/registration.php, which now only redirects.
#
# Scenarios here cover what any platform has by default. The settings-driven
# branches (teacher role, CAPTCHA, terms, extended profile, invitations, closed
# registration, ...) are covered one by one, both sides, by
# tests/CoreBundle/Controller/RegistrationControllerTest.php.
@settings
Feature: User registration
  In order to enter the system
  I need to be able to create my account

  # The scenarios below need the platform to accept registrations (plain "Yes"), whatever value earlier
  # features left behind (a special case leaves "Approval"). The @settings tag records allow_registration
  # before the first scenario and puts it back after the last one, so no other feature depends on this one.
  Scenario: Open the platform to registrations
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=allow_registration"
    And wait for the page to be loaded
    And I select "Yes" from "form_allow_registration"
    And I press "Save settings"
    And wait for the page to be loaded
    Then I should not see an error

  Scenario: Open the registration from the platform
    Given I am not logged
    And I am on the homepage
    And I wait for the page to be loaded
    Then I should see "Sign up"
    When I follow "Sign up"
    And I wait up to 30 seconds for the element "input[name='pass1']" to appear
    Then the URL should contain "/register"
    And I should see "Registration"

  Scenario: The old registration addresses lead to the new page and keep the query string
    Given I am not logged
    When I am on "/registration?username=redirected_user"
    And I wait up to 30 seconds for the element "input[name='pass1']" to appear
    Then the URL should contain "/register"
    And the field "username" should have value "redirected_user"
    When I am on "/main/auth/registration.php?username=legacy_user"
    And I wait up to 30 seconds for the element "input[name='pass1']" to appear
    Then the URL should contain "/register"
    And the field "username" should have value "legacy_user"

  Scenario: The form rejects an empty submission and mismatching passwords
    Given I am not logged
    And I am on "/register"
    And I wait up to 30 seconds for the element "input[name='pass1']" to appear
    When I press "Register"
    And I wait for the page to be loaded
    Then I should see "Required field"
    When I fill in the following:
      | firstname | Mismatch               |
      | lastname  | Passwords              |
      | email     | mismatch@example.com   |
      | username  | reg_mismatch           |
      | pass1     | user-registration00!   |
      | pass2     | another-password00!    |
    And I press "Register"
    And I wait for the page to be loaded
    Then I should not see "Your personal settings have been registered"

  # The installer defaults allow_registration to "approval", which disables the new account.
  # The @settings tag on the Feature restores the platform's own value after the last scenario.
  Scenario: Register a new account and be logged in right after
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=allow_registration"
    And wait for the page to be loaded
    And I select "Yes" from "form_allow_registration"
    And I press "Save"
    And wait for the page to be loaded
    And I should not see an error
    And I am not logged
    And I am on "/register"
    And I wait up to 30 seconds for the element "input[name='pass1']" to appear
    And I fill in the following:
      | firstname | user registration first name  |
      | lastname  | user registration last name   |
      | email     | user-registration@example.com |
      | username  | user_registration             |
      | pass1     | user-registration00!          |
      | pass2     | user-registration00!          |
    And I press "Register"
    And I wait for the page to be loaded
    Then I should see "Your personal settings have been registered"
    And I should not see an error

  Scenario: A taken username is refused
    Given I am not logged
    And I am on "/register"
    And I wait up to 30 seconds for the element "input[name='pass1']" to appear
    And I fill in the following:
      | firstname | Second                        |
      | lastname  | Registration                  |
      | email     | user-registration-2@example.com |
      | username  | user_registration             |
      | pass1     | user-registration00!          |
      | pass2     | user-registration00!          |
    And I press "Register"
    And I wait for the page to be loaded
    Then I should not see "Your personal settings have been registered"

  Scenario: Teardown — delete the registered account
    Given I am not logged
    And I am a platform administrator
    When I am on "/admin/user-list?keyword=user_registration"
    And I wait for the page to be loaded
    And I click the "[title='Delete']" icon in the row for "user-registration@example.com"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "user-registration@example.com"

    When I am on "/admin/user-list?view=deleted&keyword=user_registration"
    And I wait for the page to be loaded
    And I click the "[title='Delete permanently']" icon in the row for "user-registration@example.com"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "user-registration@example.com"
