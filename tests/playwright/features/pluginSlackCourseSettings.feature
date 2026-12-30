# The Slack plugin posts the news of a course (announcements, assignments, forum posts, deadline
# reminders) to a Slack channel. By default every course uses the channel of the platform; a teacher can
# give a course a channel of its own in the "Slack" section of the course settings. SlackCourseSettings
# adds that section; what is posted where is pinned by SlackNotificationsTest and
# SlackSendRemindersCommandTest, this file covers what a person does in the browser.
#
# Verified live (not assumed):
# - The plugin list shows Slack only in its "all" tab, and only once it is installed unless every plugin is
#   shown, hence plugin_tab=all and show_all_plugins=1. Its buttons carry data-plugin="Slack" and a
#   data-action (install, enable, disable, uninstall); uninstalling asks for a confirmation.
# - The plugin's own form (/main/admin/configure_plugin.php?plugin=Slack) is a legacy FormValidator form:
#   the fields are id Slack_<name> / name <name>, the button is "Save". The bot token is a secret: the
#   field is always empty, and once one is stored its placeholder says so. Leaving it empty keeps the
#   stored token, so a token can be replaced but never cleared from the form. That is why the scenarios
#   below go from "no token" to "token" and not the other way round.
# - The course setting is a plain text input id and name slack_channel in a collapsed <details> titled
#   "Slack" of the Vue course settings page. The section is only offered with a bot token: a webhook is
#   bound to the channel it was created for, so a channel per course would do nothing with it.
# - A value is trimmed on saving and stored in c_course_setting (variable slack_channel).
# - A learner who opens the settings page of their course gets "Access Denied", no form.
#
# The Slack plugin is global and other files run in parallel, so this file keeps everything else
# untouched: the notifications of the plugin are all off by default, so the fake bot token below never sends
# anything, and the file uses its own course, SLACKCH, which it deletes at the end. The plugin is
# uninstalled at the end, as on a fresh install.
@common @tools
Feature: Slack channel of a course
  In order to send the news of a course to the channel of its own team
  As a teacher
  I need to choose the Slack channel of my course from the course settings page

  Scenario: Install and enable the Slack plugin
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Plugins&plugin_tab=all&show_all_plugins=1"
    And I wait for the page to be loaded
    And I wait for the element "[data-testid='plugin-admin-list']" to appear
    And I fill in "plugin-admin-search" with "Slack"
    When I click the "button[data-plugin='Slack'][data-action='install']" element if it is present
    And I wait up to 60 seconds for the element "button[data-plugin='Slack'][data-action='enable'], button[data-plugin='Slack'][data-action='disable']" to appear
    And I click the "button[data-plugin='Slack'][data-action='enable']" element if it is present
    Then I wait up to 60 seconds for the element "button[data-plugin='Slack'][data-action='disable']" to appear

  @long-scenario
  Scenario: Create the Slack channel course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "SLACKCH"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    # The course list is sorted by title and paginated: search the course rather than expecting
    # it on the first page.
    And I am on "/admin/course-list?keyword=SLACKCH"
    And I wait for the page to be loaded
    Then I wait up to 60 seconds for the element "text=SLACKCH" to appear

  Scenario: Subscribe the teacher to the Slack channel course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "SLACKCH" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "[role='tab']:has-text('Teachers')" element
    And the URL should contain "type=1"
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And the URL should contain "type=1"
    And I wait for the page to be loaded
    And I fill in the following:
      | search | mmosquera |
    And I press "Search"
    And I wait for the page to be loaded
    Then I should see "Mosquera"
    And I click the "[title='Register']" element
    And I wait for the page to be loaded
    Then I should see "subscribed to the course"

  Scenario: Subscribe the learner to the Slack channel course
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on course "SLACKCH" homepage
    And I wait for the page to be loaded
    And I press "Show all"
    And I wait for the page content to settle
    And I follow the course tool "Users"
    And I wait for the page to be loaded
    And I click the "a[href*='/resources/course-users/'][href*='/subscribe']" element
    And I wait for the page to be loaded
    And I fill in the following:
      | search | acostea |
    And I press "Search"
    And I wait for the page to be loaded
    Then I should see "Costea"
    And I click the "[title='Register']" element
    And I wait for the page to be loaded
    Then I should see "subscribed to the course"

  # Without a bot token the course could only use the webhook, which cannot be redirected to another
  # channel: the section is not offered.
  Scenario: The teacher is not offered a channel while the plugin has no bot token
    Given I am a teacher
    And I wait for the page to be loaded
    When I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "text=Save settings" to appear
    Then I should not see "Slack channel"
    And I should not see the "input[name='slack_channel']" element

  Scenario: The administrator sets the bot token of the Slack app
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/main/admin/configure_plugin.php?plugin=Slack"
    And I wait for the page to be loaded
    When I fill in "bot_token" with "xoxb-playwright-test"
    And I press "Save"
    And I wait for the page to be loaded
    And I am on "/main/admin/configure_plugin.php?plugin=Slack"
    And I wait for the page to be loaded
    Then I should see the "#Slack_bot_token[placeholder^='A secret is already stored']" element

  Scenario: The course uses the channel of the platform until the teacher chooses one
    Given I am a teacher
    And I wait for the page to be loaded
    When I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "details:has(input[name='slack_channel']) > summary" to appear
    And I click the "details:has(input[name='slack_channel']) > summary" element
    Then I should see "Slack channel"
    And I should see "Leave empty to use the platform channel."
    And the field "slack_channel" should have value ""

  Scenario: The teacher gives the course a channel of its own
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "details:has(input[name='slack_channel']) > summary" to appear
    And I click the "details:has(input[name='slack_channel']) > summary" element
    # The spaces around the ID are what a copy and paste from Slack often brings along.
    When I fill in "slack_channel" with "  C0PLAYWRIGHT  "
    And I press "Save settings"
    And I wait for the page content to settle
    And I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "details:has(input[name='slack_channel']) > summary" to appear
    And I click the "details:has(input[name='slack_channel']) > summary" element
    Then the field "slack_channel" should have value "C0PLAYWRIGHT"

  Scenario: The teacher changes the channel of the course
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "details:has(input[name='slack_channel']) > summary" to appear
    And I click the "details:has(input[name='slack_channel']) > summary" element
    And the field "slack_channel" should have value "C0PLAYWRIGHT"
    When I fill in "slack_channel" with "C0SECONDONE"
    And I press "Save settings"
    And I wait for the page content to settle
    And I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "details:has(input[name='slack_channel']) > summary" to appear
    And I click the "details:has(input[name='slack_channel']) > summary" element
    Then the field "slack_channel" should have value "C0SECONDONE"

  # An empty channel is the way back to the platform channel: it must be saved as empty, not ignored.
  Scenario: The teacher goes back to the channel of the platform
    Given I am a teacher
    And I wait for the page to be loaded
    And I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "details:has(input[name='slack_channel']) > summary" to appear
    And I click the "details:has(input[name='slack_channel']) > summary" element
    And the field "slack_channel" should have value "C0SECONDONE"
    When I fill in "slack_channel" with ""
    And I press "Save settings"
    And I wait for the page content to settle
    And I am on the settings form of course "SLACKCH"
    And I wait up to 30 seconds for the element "details:has(input[name='slack_channel']) > summary" to appear
    And I click the "details:has(input[name='slack_channel']) > summary" element
    Then the field "slack_channel" should have value ""

  Scenario: A learner cannot change the channel of the course
    Given I am a student
    And I wait for the page to be loaded
    When I am on the settings form of course "SLACKCH"
    And I wait for the page content to settle
    Then I should see "Access Denied"
    And I should not see "Slack channel"
    And I should not see the "input[name='slack_channel']" element

  Scenario: Teardown — the course is deleted and the Slack plugin uninstalled
    Given I am a platform administrator
    And I wait for the page to be loaded
    And I am on "/admin/course-list?keyword=SLACKCH"
    And I wait for the page to be loaded
    And I click the "[title='Delete']" icon in the row for "SLACKCH"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "SLACKCH"
    When I am on "/main/admin/settings.php?category=Plugins&plugin_tab=all&show_all_plugins=1"
    And I wait for the page to be loaded
    And I wait for the element "[data-testid='plugin-admin-list']" to appear
    And I fill in "plugin-admin-search" with "Slack"
    And I click the "button[data-plugin='Slack'][data-action='disable']" element
    And I wait up to 60 seconds for the element "button[data-plugin='Slack'][data-action='enable']" to appear
    And I click the "button[data-plugin='Slack'][data-action='uninstall']" element
    And I click the ".p-confirmdialog-accept-button" element
    Then I wait up to 60 seconds for the element "button[data-plugin='Slack'][data-action='install']" to appear
