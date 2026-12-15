@administration
Feature: Install portal

  Scenario: Installation process
    Given I am on "/main/install/index.php"
    And I wait for the page to be loaded when ready
    Then I should see "Step 1 - Installation Language"
    Then I press "Next"
    Then I should see "Step 2 - Requirements"
    Then I press "New installation"
    Then I wait for the page to be loaded
    Then I should see "Step 3 - License"
    Then I check "accept_licence"
    Then I press "license-next"
    Then I should see "Step 4 - Database settings"
    Then wait for the page to be loaded
    # MySQL/MariaDB stays the default database system, SQLite and PostgreSQL are beta choices of the selector
    Then I should see "Database system"
    # The host is filled in on purpose, over the installer's own "localhost"
    # default: CI serves MySQL from a service container, which publishes a TCP
    # port and no Unix socket. PDO reads "localhost" as a socket.
    Then I fill in the following:
      | dbHostForm | 127.0.0.1 |
      | dbUsernameForm | root |
      | dbPassForm | root |
      | dbNameForm | chamilo |
    And I press "Check database connection"
    And wait for the page to be loaded
    And I press "step4"
    And I wait for the page to be loaded
    Then I should see "Step 5 - Configuration settings"
    Then I fill in the following:
      | passForm | admin |
      | emailForm | admin@example.com |
      | mailerDsn | null://null  |
      | mailerFromEmail | noreply@example.com |
      | mailerFromName  | Chamilo Behat install |
    Then I press "step5"
    And I wait for the page to be loaded
    Then I should see "Step 6 - Last check before install"
    When I wait for the page to be loaded
    And I press "button_step6"
    And I wait one minute for the page to be loaded
    Then I should see "Step 7"
    And I should see "Go to your newly created portal"
