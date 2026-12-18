@common @admin @lot08c
Feature: Email configuration tester
  Scenario: The email tester exposes configuration status and a form without sending mail
    Given I am a platform administrator
    When I am on "/admin/email_tester"
    And I wait for the element "[data-testid='email-tester-transport']" to appear
    Then I should see the "[data-testid='email-tester-form']" element
    And I should see the "#test_email_destination" element
    And I should see the "#test_email_subject" element
    And I should see the "#test_email_content" element
    And I should see the ".app-breadcrumb a[href='/admin/system']" element
