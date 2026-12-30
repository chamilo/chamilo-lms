@common @tools
Feature: Global security reports
  Scenario: An administrator can open login attempts and filter by username
    Given I am a platform administrator
    When I am on "/admin/security/login-attempts"
    And I wait for the element "#security-report-username" to appear
    Then I should see the ".app-breadcrumb a[href$='/admin/security']" element
    And I should see the "input#security-report-from:not([type='date'])" element
    And I should see the "input#security-report-to:not([type='date'])" element
    And I should see the "[data-testid='security-report-table']" element
    And I should see the "[data-testid='temporary-password-logins']" element
    When I fill in "username" with "qa10b_no_matching_login_987654321"
    And I click the "#security-report-search" element
    And I wait for the page content to settle
    Then I should not see an error

  Scenario: An administrator can open the IDS report
    Given I am a platform administrator
    When I am on "/admin/security/simple-ids"
    And I wait for the element "#security-report-type" to appear
    Then I should see the ".app-breadcrumb a[href$='/admin/security']" element
    And I should see the "input#security-report-from:not([type='date'])" element
    And I should see the "input#security-report-to:not([type='date'])" element
    And I should see the "[data-testid='security-report-table']" element
    And I should not see an error

  Scenario: Date-only filters are restored and can be cleared
    Given I am a platform administrator
    When I am on "/admin/security/login-attempts?to=2000-12-31"
    And I wait for the element "#security-report-to" to appear
    Then the field "security-report-to" should contain "2000"
    And the field "security-report-from" should have value ""
    When I click the "#security-report-search" element
    And I wait for the page content to settle
    Then I should not see an error
    When I click the "#security-report-reset" element
    Then the field "security-report-to" should have value ""
    And the field "security-report-from" should have value ""

  Scenario: A student cannot retrieve shared security records
    Given I am a student
    Then a JSON request to "/admin/security/login-attempts-data" should be answered with status 403
    And a JSON request to "/admin/security/simple-ids-data" should be answered with status 403
