# The admin workflow is covered by StudentLinkingRequestsControllerTest and manual
# browser tests with the setting enabled. These scenarios must not change shared settings.
Feature: Student linking requests administration access
  In order to protect private HR manager links
  As a platform administrator
  I need the management page to be restricted to administrators

  Scenario: A teacher cannot manage student linking requests
    Given I am a teacher
    And I am on "/admin/student-linking-requests"
    And I wait very long for the page to be loaded
    Then I should not see "Student linking requests"

  Scenario: A student cannot manage student linking requests
    Given I am a student
    And I am on "/admin/student-linking-requests"
    And I wait very long for the page to be loaded
    Then I should not see "Student linking requests"

  Scenario: An HR manager cannot administer student linking requests
    Given I am an HR manager
    And I am on "/admin/student-linking-requests"
    And I wait very long for the page to be loaded
    Then I should not see "Student linking requests"
