@common @tools @lot10d
Feature: File integrity monitoring
  Scenario: A global administrator sees the report and administrative actions
    Given I am a platform administrator
    When I am on "/admin/security/file-integrity"
    And I wait for the element "[data-testid='file-integrity-report']" to appear
    Then I should see the ".app-breadcrumb a[href$='/admin/security']" element
    And I should see the "[data-testid='file-integrity-history']" element
    And I should see the "#file-integrity-scan" element
    And I should see the "#file-integrity-pause-password" element
    And I should see the "#file-integrity-rebaseline-password" element
    And I should not see an error

  Scenario: A student cannot retrieve the installation-wide integrity report
    Given I am a student
    Then a JSON request to "/admin/security/file-integrity-data" should be answered with status 403
    When I am on "/admin/security/file-integrity"
    And I wait for the page content to settle
    Then I should not see the "#file-integrity-scan" element
