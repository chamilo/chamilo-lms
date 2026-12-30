# The course settings of the BigBlueButton plugin were only offered by the
# legacy course settings form, which the Vue course settings page replaced
# without them: a teacher could no longer let the learners start the
# conference of their group (refs BT#23913). BbbCourseSettings now adds them as
# a "Videoconference" section of that page.
#
# - Each box is offered according to BbbPlugin::validateCourseSetting(), as the
#   legacy form did. "Allow conference in groups" depends on a portal setting of
#   the plugin, so it is not asserted here; the two boxes checked below are
#   offered whenever the course settings of the plugin are not locked.
# - The boxes are BaseCheckbox inputs whose id and name are the setting names.
# - The plugin list only shows BigBlueButton in its "all" tab, and only once it
#   is installed unless every plugin is shown, hence plugin_tab=all and
#   show_all_plugins=1. Its buttons
#   carrying data-plugin="Bbb" and a data-action (install, enable, disable,
#   uninstall), each an AJAX POST followed by a catalog refresh (with uninstall confirmation). A fresh install
#   has the plugin not installed; a dev instance may have it installed and
#   enabled, hence the "if it is present" clicks.
#
# The course setting is switched back off, and the plugin disabled and
# uninstalled at the end, as on a fresh install.
@common @tools
Feature: Videoconference settings of a course
  In order to let the learners start the conference of their group
  As a teacher
  I need to change the videoconference options of my course from the course settings page

  Scenario: Install and enable the BigBlueButton plugin
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Plugins&plugin_tab=all&show_all_plugins=1"
    And I wait for the page to be loaded
    And I wait for the element "[data-testid='plugin-admin-list']" to appear
    And I fill in "plugin-admin-search" with "Bbb"
    When I click the "button[data-plugin='Bbb'][data-action='install']" element if it is present
    And I wait up to 60 seconds for the element "button[data-plugin='Bbb'][data-action='enable'], button[data-plugin='Bbb'][data-action='disable']" to appear
    And I click the "button[data-plugin='Bbb'][data-action='enable']" element if it is present
    Then I wait up to 60 seconds for the element "button[data-plugin='Bbb'][data-action='disable']" to appear

  Scenario: The teacher lets the learners start the conference of their group
    Given I am a platform administrator
    And I am on the settings form of course "TEMP"
    And I wait for the page to be loaded when ready
    When I click element "summary" containing text "Videoconference"
    Then I should see "Record and store sessions"
    And I should see "Allow students to start conference in their groups."
    And the checkbox "big_blue_button_students_start_conference_in_groups" should not be checked
    When I check "big_blue_button_students_start_conference_in_groups"
    And I press "Save settings"
    And I wait for the page to be loaded when ready
    And I am on the settings form of course "TEMP"
    And I wait for the page to be loaded when ready
    And I click element "summary" containing text "Videoconference"
    Then the checkbox "big_blue_button_students_start_conference_in_groups" should be checked

  Scenario: The teacher switches the option back off
    Given I am a platform administrator
    And I am on the settings form of course "TEMP"
    And I wait for the page to be loaded when ready
    And I click element "summary" containing text "Videoconference"
    When I uncheck "big_blue_button_students_start_conference_in_groups"
    And I press "Save settings"
    And I wait for the page to be loaded when ready
    And I am on the settings form of course "TEMP"
    And I wait for the page to be loaded when ready
    And I click element "summary" containing text "Videoconference"
    Then the checkbox "big_blue_button_students_start_conference_in_groups" should not be checked

  Scenario: Disable and uninstall the BigBlueButton plugin
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Plugins&plugin_tab=all&show_all_plugins=1"
    And I wait for the page to be loaded
    And I wait for the element "[data-testid='plugin-admin-list']" to appear
    And I fill in "plugin-admin-search" with "Bbb"
    When I click the "button[data-plugin='Bbb'][data-action='disable']" element
    And I wait up to 60 seconds for the element "button[data-plugin='Bbb'][data-action='enable']" to appear
    And I click the "button[data-plugin='Bbb'][data-action='uninstall']" element
    And I click the ".p-confirmdialog-accept-button" element
    Then I wait up to 60 seconds for the element "button[data-plugin='Bbb'][data-action='install']" to appear
    And I am on the settings form of course "TEMP"
    And I wait for the page to be loaded when ready
    And I should not see "Allow students to start conference in their groups."
