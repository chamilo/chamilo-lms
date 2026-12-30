# The public password-recovery request form is the Vue page served at /lost-password.
# Legacy token-processing URLs remain compatible, but the legacy request form redirects here.
Feature: Password recovery
  In order to regain access to my account
  I need to be able to request password recovery from the public interface

  Scenario: Open password recovery from the login page
    Given I am not logged
    And I am on "/login"
    And I wait up to 30 seconds for the element "#forgot" to appear
    When I follow "Forgot your password?"
    And I wait up to 30 seconds for the element "input[name='user']" to appear
    Then the URL should contain "/lost-password"
    And I should see "Username or e-mail address"

  Scenario: The legacy request address redirects to the Vue page
    Given I am not logged
    When I am on "/main/auth/lostPassword.php"
    And I wait up to 30 seconds for the element "input[name='user']" to appear
    Then the URL should contain "/lost-password"

  Scenario: The form validates the required identifier
    Given I am not logged
    And I am on "/lost-password?normal=1"
    And I wait up to 30 seconds for the element "input[name='user']" to appear
    When I press "Send message"
    Then I should see "Required field"

  Scenario: Unknown accounts receive the generic confirmation
    Given I am not logged
    And I am on "/lost-password?normal=1"
    And I wait up to 30 seconds for the element "input[name='user']" to appear
    When I fill in "user" with "password_recovery_missing_account_2026"
    And I press "Send message"
    Then I should see "Check your e-mail and follow the instructions."
