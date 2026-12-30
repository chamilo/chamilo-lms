@common @tools
Feature: Administrative privacy requests
  Scenario: An administrator can open and filter pending privacy requests
    Given I am a platform administrator
    When I am on "/admin/gdpr/requests"
    And I wait for the element "#gdpr-keyword" to appear
    Then I should see the ".app-breadcrumb a[href$='/admin/privacy']" element
    And I should see the "[data-testid='gdpr-requests-table']" element
    When I fill in "keyword" with "qa10c_no_matching_privacy_request_987654321"
    And I click the "#gdpr-search" element
    And I wait for the page content to settle
    Then I should not see an error

  Scenario: The legacy consent list opens the new administration
    Given I am a platform administrator
    When I am on "/main/admin/user_list_consent.php?keyword=qa10c"
    And I wait for the element "#gdpr-keyword" to appear
    Then the field "keyword" should have value "qa10c"
    And I should see the ".app-breadcrumb a[href$='/admin/privacy']" element

  Scenario: A student cannot retrieve private administrative requests
    Given I am a student
    Then a JSON request to "/admin/gdpr/requests-data" should be answered with status 403
