# The User Remote Services plugin adds its services to the left sidebar menu, through the
# chamilo.event.sidebar_menu_build event that any plugin can listen to (SidebarMenuBuildEvent), and each
# service can be limited to some roles.
#
# Verified live before writing these steps:
# - the plugin list (/main/admin/settings.php?category=Plugins) has one row per plugin, titled
#   "User Remote Services", whose buttons carry data-plugin="UserRemoteService" and a data-action
#   (install, enable, disable, uninstall). Each action is an AJAX POST followed by a catalog refresh; uninstall requires confirmation; a fresh install has the plugin not installed, a dev instance may have it installed;
# - the plugin needs a salt (configure_plugin.php, field "salt", button "submit_button") before it shows
#   any service;
# - the administration page (/plugin/UserRemoteService/admin.php) has a creation form ("title", "url",
#   one checkbox per role with the id create-service-<role code in lower case>, one radio button per
#   menu icon, hidden behind a label with the id create-service-icon-<MDI class>) and, in each row of the
#   service table, a "Change icon" disclosure (same icons, "Save icon" button) and an "Edit roles"
#   disclosure with the same checkboxes and a "Save roles" button;
# - the sidebar loads the plugin entries after the page (GET /sidebar-menu/plugin-items), so each check
#   first waits for an entry that must be there, then looks for the one that must not;
# - the confirmation of each action is a transient toast: the checks read the role badges of the service
#   table instead (span.rounded-full), not the whole row, whose hidden "Edit roles" form lists every role;
# - the menu follows the roles strictly, without the role hierarchy (every staff role implies Learner),
#   while an administrator may open every service from the administration page.
#
# The services are deleted and the plugin disabled and uninstalled at the end, as on a fresh install.
@common @admin
Feature: User Remote Services in the sidebar menu
  In order to give each population its own external services
  As an administrator
  I want to show each remote service in the sidebar menu of the roles I choose only

  # Installing and enabling are AJAX actions followed by a reload, which can take long on a loaded server.
  @long-scenario
  Scenario: Install and enable the plugin
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Plugins"
    And I wait for the page to be loaded
    And I wait for the element "[data-testid='plugin-admin-list']" to appear
    And I fill in "plugin-admin-search" with "UserRemoteService"
    When I click the "button[data-plugin='UserRemoteService'][data-action='install']" element if it is present
    And I wait up to 60 seconds for the element "button[data-plugin='UserRemoteService'][data-action='enable'], button[data-plugin='UserRemoteService'][data-action='disable']" to appear
    And I click the "button[data-plugin='UserRemoteService'][data-action='enable']" element if it is present
    Then I wait up to 60 seconds for the element "button[data-plugin='UserRemoteService'][data-action='disable']" to appear

  Scenario: Configure the salt
    Given I am a platform administrator
    And I am on "/main/admin/configure_plugin.php?plugin=UserRemoteService"
    And I wait for the page to be loaded
    When I fill in "salt" with "urs-playwright-salt"
    And I press "submit_button"
    And I wait for the page to be loaded
    And I am on "/plugin/UserRemoteService/admin.php"
    Then I should not see "Configure a salt before exposing remote service links"

  Scenario: Create a service reserved to teachers
    Given I am a platform administrator
    And I am on "/plugin/UserRemoteService/admin.php"
    And I wait for the page to be loaded
    When I fill in "title" with "URS teacher service"
    And I fill in "url" with "https://example.org/urs-teacher"
    And I check "create-service-role_teacher"
    And I click the "label[for='create-service-icon-mdi-school']" element
    And I press "Add service to menu bar"
    And I wait for the page to be loaded
    Then I wait for the element "tr:has(td:text-is('URS teacher service')) span.rounded-full:text-is('Teacher')" to appear
    And I wait for the element "tr:has(td:text-is('URS teacher service')) td:first-child span.mdi-school" to appear

  Scenario: Create a service for every user
    Given I am a platform administrator
    And I am on "/plugin/UserRemoteService/admin.php"
    And I wait for the page to be loaded
    When I fill in "title" with "URS shared service"
    And I fill in "url" with "https://example.org/urs-shared"
    And I press "Add service to menu bar"
    And I wait for the page to be loaded
    Then I wait for the element "tr:has(td:text-is('URS shared service')) span.rounded-full:text-is('All users')" to appear

  # The administrator holds ROLE_ADMIN only: the service reserved to teachers is not in their menu.
  # A service created without choosing an icon gets the default one.
  Scenario: The menu of the administrator follows the roles
    Given I am a platform administrator
    And I am on "/home"
    When I wait up to 60 seconds for the element ".p-panelmenu a:has-text('URS shared service')" to appear
    Then I should not see "URS teacher service"
    And I wait for the element ".p-panelmenu a:has-text('URS shared service') .mdi-web" to appear

  Scenario: Change the icon of the service for every user
    Given I am a platform administrator
    And I am on "/plugin/UserRemoteService/admin.php"
    And I wait for the page to be loaded
    When I click the "summary:has-text('Change icon')" icon in the row for "URS shared service"
    And I click the "label[title='mdi-robot']" icon in the row for "URS shared service"
    And I click the "button:has-text('Save icon')" icon in the row for "URS shared service"
    And I wait for the page to be loaded
    Then I wait for the element "tr:has(td:text-is('URS shared service')) td:first-child span.mdi-robot" to appear
    Given I am on "/home"
    Then I wait up to 60 seconds for the element ".p-panelmenu a:has-text('URS shared service') .mdi-robot" to appear

  Scenario: Remember the iframe page of the service reserved to teachers
    Given I am a platform administrator
    And I am on "/plugin/UserRemoteService/admin.php"
    And I wait for the page to be loaded
    Then I remember the link "a[href*='iframe.php']" in the row for "URS teacher service"

  Scenario: A teacher sees both services and opens the one reserved to teachers
    Given I am a teacher
    And I am on "/home"
    When I wait up to 60 seconds for the element ".p-panelmenu a:has-text('URS shared service')" to appear
    And I wait up to 60 seconds for the element ".p-panelmenu a:has-text('URS teacher service') .mdi-school" to appear
    And I click the ".p-panelmenu a:has-text('URS teacher service')" element
    Then I wait for the element "iframe[src^='https://example.org/urs-teacher']" to appear

  Scenario: A learner only sees the service for every user and cannot open the other one
    Given I am a student
    And I am on "/home"
    When I wait up to 60 seconds for the element ".p-panelmenu a:has-text('URS shared service')" to appear
    Then I should not see "URS teacher service"
    When I am on the remembered link
    And I wait for the page to be loaded
    Then I should not see the "iframe[src^='https://example.org/urs-teacher']" element

  Scenario: Give the learners access to the service reserved to teachers
    Given I am a platform administrator
    And I am on "/plugin/UserRemoteService/admin.php"
    And I wait for the page to be loaded
    When I click the "summary:has-text('Edit roles')" icon in the row for "URS teacher service"
    And I click the "input[value='ROLE_STUDENT']" icon in the row for "URS teacher service"
    And I click the "button:has-text('Save roles')" icon in the row for "URS teacher service"
    And I wait for the page to be loaded
    Then I wait for the element "tr:has(td:text-is('URS teacher service')) span.rounded-full:text-is('Learner')" to appear

  Scenario: The learner now sees and opens the service
    Given I am a student
    And I am on "/home"
    When I wait up to 60 seconds for the element ".p-panelmenu a:has-text('URS teacher service')" to appear
    And I am on the remembered link
    Then I wait for the element "iframe[src^='https://example.org/urs-teacher']" to appear

  Scenario Outline: Delete "<service>"
    Given I am a platform administrator
    And I am on "/plugin/UserRemoteService/admin.php"
    And I wait for the page to be loaded
    When I click the "button[title='Delete service']" icon in the row for "<service>"
    And I wait for the page to be loaded
    Then I should not see "<service>"

    Examples:
      | service             |
      | URS teacher service |
      | URS shared service  |

  @long-scenario
  Scenario: Disable and uninstall the plugin
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Plugins"
    And I wait for the page to be loaded
    And I wait for the element "[data-testid='plugin-admin-list']" to appear
    And I fill in "plugin-admin-search" with "UserRemoteService"
    When I click the "button[data-plugin='UserRemoteService'][data-action='disable']" element
    And I wait up to 60 seconds for the element "button[data-plugin='UserRemoteService'][data-action='enable']" to appear
    And I click the "button[data-plugin='UserRemoteService'][data-action='uninstall']" element
    And I click the ".p-confirmdialog-accept-button" element
    Then I wait up to 60 seconds for the element "button[data-plugin='UserRemoteService'][data-action='install']" to appear
