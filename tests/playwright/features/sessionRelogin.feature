Feature: Sign back in when the session is lost
  In order not to lose the page I am working on when my session expires
  As a logged in user
  I need to sign back in from a dialog on the same page

  # The server session is dropped without navigating (see "my server session expires while I stay on
  # the page"). Pages under /main/ (legacy) have no Vue shell and keep the server redirect to the login.

  Scenario: A student signs back in and stays on the same page
    Given I am a student
    And I am on "/resources/ccalendarevent"
    And wait for the page to be loaded
    When my server session expires while I stay on the page
    Then the session dialog should be visible
    When I sign back in from the session dialog as "acostea" with password "acostea"
    Then the session dialog should not be visible
    And the URL should contain "/resources/ccalendarevent"
    And the server session should belong to "acostea"

  Scenario: A wrong password keeps the dialog open and the session lost
    Given I am a student
    And I am on "/resources/ccalendarevent"
    And wait for the page to be loaded
    When my server session expires while I stay on the page
    Then the session dialog should be visible
    When I sign back in from the session dialog as "acostea" with password "not-the-password"
    Then the session dialog should be visible
    And the URL should contain "/resources/ccalendarevent"

  Scenario: Another account signing in rebuilds the whole app instead of keeping the previous user's page
    Given I am a student
    And I am on "/resources/ccalendarevent"
    And wait for the page to be loaded
    When my server session expires while I stay on the page
    Then the session dialog should be visible
    When I sign back in from the session dialog as "mmosquera" with password "mmosquera"
    Then the URL should not contain "/resources/ccalendarevent"
    And the server session should belong to "mmosquera"
    And the session dialog should not be visible

  # The course home also fires requests that are denied once the session is gone. They must not add a
  # permanent "access denied" warning on top of the sign-in dialog.
  Scenario: The sign-in dialog is not followed by a permission warning on a course home
    Given I am a student
    And I am on course "TEMP" homepage
    And wait for the page to be loaded
    When my server session expires while I stay on the page
    Then the session dialog should be visible
    And I should not see "Access to this resource has been denied" within 5 seconds
