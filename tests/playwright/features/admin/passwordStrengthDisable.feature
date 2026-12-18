@common @tools @lot10d
Feature: Password strength account remediation
  Scenario: An administrator can access the password strength remediation screen
    Given I am a platform administrator
    When I am on "/admin/security/password-strength"
    And I wait for the element "#password-strength-start-button" to appear
    Then I should see the ".app-breadcrumb a[href$='/admin/security']" element
    And I should see the "#password-castle-demo" element
    And I should see the "#password-strength-user-ids-filter" element
    And I should not see an error

  Scenario: A student cannot retrieve the password strength report
    Given I am a student
    Then a JSON request to "/admin/security/password-strength-data" should be answered with status 403
    When I am on "/admin/security/password-strength"
    And I wait for the page content to settle
    Then I should not see the "#password-strength-start-button" element
