# Installs Chamilo through the web wizard on a beta database system (SQL Server or Oracle).
#
# Run by the CI jobs of .github/workflows/database_beta.yml, one scenario per job, against a database that
# the job started: yarn test:playwright:install:sqlserver / yarn test:playwright:install:oracle. The main suite
# never runs them (package.json excludes @installbeta), and they destroy nothing but must never be pointed at a
# real environment: the installer writes .env and creates the whole schema.
#
# The credentials are the ones of the throwaway service containers of that workflow.
#
# SQL Server: the "sa" account of the container, and a database the installer creates. The container signs its
# own certificate, hence the "trust the server certificate" box.
# Oracle: the schema owner "chamilo" and the service FREEPDB1 must exist before (Oracle has no CREATE DATABASE for
# a web application); the schema must be empty. Creating the schema takes several minutes on Oracle.
Feature: Install Chamilo on a beta database system

  @installbeta_sqlserver
  Scenario: Install on SQL Server (beta)
    Given I am on "/main/install/index.php"
    And I wait for the page to be loaded when ready
    Then I should see "Step 1 - Installation Language"
    Then I press "Next"
    Then I should see "Step 2 - Requirements"
    # The drivers of the database systems have their own group, and the wizard only goes on with one available.
    And I should see "PHP extensions for the database"
    And I should see "SQL Server (beta) support"
    Then I press "New installation"
    Then I wait for the page to be loaded
    Then I should see "Step 3 - License"
    Then I check "accept_licence"
    Then I press "license-next"
    Then I should see "Step 4 - Database settings"
    Then wait for the page to be loaded
    When I choose the database system "SQL Server (beta)"
    Then I should see "Trust the server certificate"
    And I fill in the following:
      | dbHostForm     | 127.0.0.1         |
      | dbUsernameForm | sa                |
      | dbPassForm     | Chamilo_Beta_2026 |
      | dbNameForm     | chamilo           |
    And I check "dbTrustServerCertificateForm"
    And I press "Check database connection"
    And wait for the page to be loaded
    And I press "step4"
    And I wait for the page to be loaded
    Then I should see "Step 5 - Configuration settings"
    Then I fill in the following:
      | passForm            | admin                 |
      | emailForm           | admin@example.com     |
      | mailerDsn           | null://null           |
      | mailerFromEmail     | noreply@example.com   |
      | mailerFromName      | Chamilo beta install  |
    Then I press "step5"
    And I wait for the page to be loaded
    Then I should see "Step 6 - Last check before install"
    And I should see "SQL Server (beta)"
    When I wait for the page to be loaded
    And I press "button_step6"
    And I wait up to 1200 seconds for the element "text=Go to your newly created portal" to appear
    Then I should see "Step 7"

  @installbeta_oracle
  Scenario: Install on Oracle (beta)
    Given I am on "/main/install/index.php"
    And I wait for the page to be loaded when ready
    Then I should see "Step 1 - Installation Language"
    Then I press "Next"
    Then I should see "Step 2 - Requirements"
    And I should see "PHP extensions for the database"
    And I should see "Oracle (beta) support"
    Then I press "New installation"
    Then I wait for the page to be loaded
    Then I should see "Step 3 - License"
    Then I check "accept_licence"
    Then I press "license-next"
    Then I should see "Step 4 - Database settings"
    Then wait for the page to be loaded
    When I choose the database system "Oracle (beta)"
    Then I should see "Service name"
    And I fill in the following:
      | dbHostForm     | 127.0.0.1    |
      | dbUsernameForm | chamilo      |
      | dbPassForm     | chamilo_beta |
      | dbNameForm     | FREEPDB1     |
    And I press "Check database connection"
    And wait for the page to be loaded
    And I press "step4"
    And I wait for the page to be loaded
    Then I should see "Step 5 - Configuration settings"
    Then I fill in the following:
      | passForm            | admin                 |
      | emailForm           | admin@example.com     |
      | mailerDsn           | null://null           |
      | mailerFromEmail     | noreply@example.com   |
      | mailerFromName      | Chamilo beta install  |
    Then I press "step5"
    And I wait for the page to be loaded
    Then I should see "Step 6 - Last check before install"
    And I should see "Oracle (beta)"
    When I wait for the page to be loaded
    And I press "button_step6"
    And I wait up to 1800 seconds for the element "text=Go to your newly created portal" to appear
    Then I should see "Step 7"
