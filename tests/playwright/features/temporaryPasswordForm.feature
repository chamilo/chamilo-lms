@temporaryPasswordForm
Feature: Mandatory temporary password change
  Scenario: A restricted account can use the password form without starting the normal application
    When I open the mandatory password form with a disposable temporary account
    Then the temporary password form works without weakening the account guard
