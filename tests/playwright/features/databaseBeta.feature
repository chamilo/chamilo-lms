# Basic use of a portal installed on a beta database system (SQL Server or Oracle).
#
# These scenarios exist for the CI jobs that install Chamilo on one of those systems
# (.github/workflows/database_beta.yml). They are NOT part of the main suite, whose
# database is MySQL: package.json's test:playwright excludes the @databasebeta tag, and
# test:playwright:databasebeta runs only it. They prove the platform works end to end on
# the system under test: log in, read the administration lists, create a course, create
# content in it, create a user, and delete what was created.
#
# The scenarios share one course (BETADB) and run in file order, with a single worker, so
# each one can rely on the one before it. The file leaves the database as it found it, apart
# from the soft-deleted learner, whose username stays reserved by design (USER_SOFT_DELETED):
# a fresh CI database never meets it again, and a repeated local run picks another username.
@databasebeta
Feature: Basic use of a portal on a beta database system
  In order to trust a beta database system
  An administrator should be able to log in and manage a course and its content

  Scenario: The administrator logs in and the pages that read the database open
    Given I am a platform administrator
    And I am on "/home"
    And I wait for the page to be loaded
    Then I should not see an error
    When I am on "/admin/user-list"
    And I wait for the page to be loaded
    Then I should see "admin"
    And I should not see an error
    When I am on "/admin/course-list"
    And I wait for the page to be loaded
    Then I should not see an error

  Scenario: Create a course
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "BETADB"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    Then I should see "BETADB"

  Scenario: The course and its tools open
    Given I am a platform administrator
    And I am on course "BETADB" homepage
    And I wait for the page to be loaded
    Then I should not see an error
    When I follow "Course description"
    And I wait for the page to be loaded
    Then I should not see an error
    When I am on course "BETADB" homepage
    And I wait for the page to be loaded
    And I follow "Documents"
    And I wait for the page to be loaded
    Then I should not see an error

  Scenario: Create an announcement in the course
    Given I am a platform administrator
    And I am on course "BETADB" homepage
    When I follow the course tool "Announcements"
    And I follow "Add an announcement"
    Then I wait for the element "#announcement_recipients" to appear
    When I fill in the following:
      | title | Beta database announcement |
    And I fill in the active tinymce editor with "Announcement written on a beta database system"
    And I press "Preview"
    Then I should see "Announcement will be sent to"
    When I press "Save"
    Then I should see "Beta database announcement"
    And I should not see an error

  Scenario: Create a link in the course
    Given I am a platform administrator
    And I am on course "BETADB" homepage
    And I wait for the page to be loaded
    And I follow the course tool "Links"
    And I wait up to 30 seconds for the element "button:has-text('Add a link')" to appear
    When I press "Add a link"
    And I wait up to 30 seconds for the element "input[name='url']" to appear
    And I fill in the following:
      | url   | http://www.chamilo.org     |
      | title | Beta database link         |
    And I press "Save link"
    Then I wait up to 30 seconds for the element "h6:has-text('Beta database link')" to appear
    And I should not see an error

  Scenario: Create a test in the course
    Given I am a platform administrator
    And I am on course "BETADB" homepage
    And I wait for the page to be loaded
    And I follow "Tests"
    And I wait for the page content to settle
    And I follow "Create exercise"
    And I wait for the page content to settle
    And I fill in "title" with "Beta database test"
    And I press "Proceed to questions"
    And I wait for the page content to settle
    Then I should see "0 questions"

  Scenario: Create a learner and see them in the user list
    Given I am a platform administrator
    And I am on "/admin/user-add"
    And I wait up to 60 seconds for the element "#firstname" to appear
    And I fill in "firstname" with "Beta"
    And I fill in "lastname" with "Learner"
    And I fill in "email" with a unique email prefixed "beta.learner"
    And I fill in "username" with a unique value prefixed "betalearner"
    And I check the "No" radio button
    And I press "Add"
    And wait very long for the page to be loaded
    Then I should not see an error
    When I am on "/admin/user-list"
    And wait for the page to be loaded when ready
    And I fill in "keyword" with "Learner"
    And I press "Search"
    And wait for the page to be loaded when ready
    Then I wait up to 10 seconds for the element "tr:has-text('Beta')" to appear

  Scenario: Delete the course
    Given I am a platform administrator
    And I am on "/admin/course-list?keyword=BETADB"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "BETADB"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "BETADB"
