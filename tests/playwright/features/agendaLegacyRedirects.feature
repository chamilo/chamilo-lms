Feature: Sessions plan from the reporting
  In order to see the sessions of the year
  As an administrator
  I need the reporting toolbar to open the sessions plan

  Scenario: The sessions reporting toolbar opens the Vue sessions plan
    Given I am a platform administrator
    When I am on "/reporting/sessions"
    And I wait for the element "a[title='Sessions plan calendar']" to appear
    And I click the "a[title='Sessions plan calendar']" element
    And I wait for the URL to contain "/resources/ccalendarevent/sessions-plan"
    Then I should see "Sessions plan calendar"
