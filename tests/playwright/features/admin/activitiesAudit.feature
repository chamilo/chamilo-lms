@common @tools
Feature: Activities audit administration
  Scenario: An administrator can open the global audit and search
    Given I am a platform administrator
    And I am on "/admin/activities-audit"
    And I wait for the page content to settle
    Then I should see the "#activities-audit-keyword" element
    And I should see the "[data-testid='activities-audit-table']" element
    And I should see the ".app-breadcrumb a[href$='/admin/security']" element
    When I fill in "keyword" with "qa10a_no_matching_event_987654321"
    And I click the "#activities-audit-search" element
    And I wait for the page content to settle
    Then I should not see an error
    When I am on "/main/admin/activities_audit.php?keyword=course_created"
    And I wait for the page content to settle
    Then I should see the "#activities-audit-keyword" element

  Scenario: A student cannot access audit data or event types
    Given I am a student
    And I am on "/admin/activities-audit"
    And I wait for the page content to settle
    Then I should not see the "#activities-audit-keyword" element
    And a JSON request to "/admin/activities-audit-data" should be answered with status 403
    And a JSON request to "/admin/activities-audit-data/event-types" should be answered with status 403

  Scenario: Audit session links prefer the modern overview when available
    Given I am a platform administrator
    And the activities audit has simulated session navigation rows
    And I am on "/admin/activities-audit"
    Then I should see the "[data-testid='activities-audit-table'] a[href='/admin/session-overview?id_session=900001']" element
    And I should see the "[data-testid='activities-audit-table'] a[href='/main/session/resume_session.php?id_session=900002']" element
    And I should not see the "[data-testid='activities-audit-table'] a[href='/main/session/resume_session.php?id_session=900001']" element
