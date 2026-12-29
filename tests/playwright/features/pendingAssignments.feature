# "Pending assignments" (/courses/assignments/pending, formerly main/work/pending.php) lists the work learners
# submitted in every course the user corrects, so that a teacher finds what is left to correct without opening
# each course. Who sees what is pinned by tests/CoreBundle/Controller/PendingAssignmentControllerTest.php;
# this feature covers what the user sees and does: the list, its filters, opening a submission, the redirect
# of the old address, the main menu entries (hidden by default) and the access of each role.
#
# Self-contained: creates its own assignment in TEMP, has acostea send work to it, and deletes it at the end.
# The "Main menu entries" setting is changed for one scenario and put back as it was found.
@common @tools
Feature: Pending assignments across courses
  Teachers find in one list the work learners sent in all their courses

  Scenario: Create an assignment
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow "Assignments"
    And wait for the page to be loaded when ready
    Then I press "Create Assignment"
    And wait for the page to be loaded
    When I fill in the following:
      | Assignment name | PNDASG Work |
    And I fill in the active tinymce editor with "Pending assignments description"
    And I press "Save"
    And wait for the page to be loaded when ready
    Then I should see "Assignment created"

  # acostea must belong to TEMP: idempotent, as in toolWork.feature.
  Scenario: Subscribe acostea to TEMP so she can send work
    Given I am a platform administrator
    And I make sure "acostea" is subscribed to the course with id 3 with status 5

  Scenario: The learner sends work to the assignment
    Given I am not logged
    And I am a student
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow "Assignments"
    And wait for the page to be loaded when ready
    Then I follow "PNDASG Work"
    And wait for the page to be loaded when ready
    Then I press "Upload file"
    And wait for the page to be loaded
    Then I attach the file "/public/favicon.ico" to the upload dropzone
    And I press "Submit"
    And wait for the page to be loaded when ready
    Then I should see "File uploaded successfully"

  Scenario: The administrator finds the work, filters the list and opens the submission
    Given I am a platform administrator
    And I am on "/courses/assignments/pending"
    And I wait up to 30 seconds for the element "text=PNDASG Work" to appear
    Then I should see "Pending assignments"
    When I select the dropdown option "TEMP" in "pending-assignment-course"
    And I press "Search"
    And I wait up to 30 seconds for the element "text=PNDASG Work" to appear
    Then the URL should contain "course="
    # Not corrected yet: listed as not reviewed, and gone when only the reviewed work is asked for.
    When I select the dropdown option "Not reviewed" in "pending-assignment-status"
    And I press "Search"
    Then I wait up to 30 seconds for the element "text=PNDASG Work" to appear
    When I select the dropdown option "Reviewed" in "pending-assignment-status"
    And I press "Search"
    And I wait until I no longer see "PNDASG Work"
    When I select the dropdown option "All" in "pending-assignment-status"
    And I press "Search"
    And I wait up to 30 seconds for the element "text=PNDASG Work" to appear
    # Correcting opens the dialog of the assignment tool, in the course of the submission.
    When I click the "[aria-label='Correct and grade']" icon in the row for "PNDASG Work"
    And I wait up to 30 seconds for the element ".p-dialog" to appear
    Then the URL should contain "cid="
    And I should see "Pending assignments description"
    When I press "Cancel"
    And I wait until I no longer see "Pending assignments description"
    Then the URL should not contain "cid="

  # The colour filter keeps the work of the learners that the list view of the gradebook of the course highlights:
  # yellow for a completed manual validation item, green for the minimum certification score. acostea has
  # neither in TEMP, so her work must disappear with either colour and come back with "None".
  Scenario: The administrator filters the work by the colour of the learner in the gradebook
    Given I am a platform administrator
    And I am on "/courses/assignments/pending"
    And I wait up to 30 seconds for the element "text=PNDASG Work" to appear
    When I select the dropdown option "Yellow" in "pending-assignment-highlight"
    And I press "Search"
    Then I wait until I no longer see "PNDASG Work"
    And the URL should contain "highlight=yellow"
    When I select the dropdown option "Green" in "pending-assignment-highlight"
    And I press "Search"
    Then I wait until I no longer see "PNDASG Work"
    And the URL should contain "highlight=green"
    When I select the dropdown option "None" in "pending-assignment-highlight"
    And I press "Search"
    Then I wait up to 30 seconds for the element "text=PNDASG Work" to appear
    And the URL should not contain "highlight="

  Scenario: The old address opens the new page with its filters
    Given I am a platform administrator
    And I am on "/main/work/pending.php?status=2"
    And I wait up to 30 seconds for the element "#pending-assignment-status" to appear
    Then the URL should contain "/courses/assignments/pending?status=2"
    And I wait up to 30 seconds for the element "text=PNDASG Work" to appear

  Scenario: The main menu entries are hidden by default and can be turned on
    Given I am a platform administrator
    And I am on "/courses"
    And I wait for the page to be loaded
    Then I should not see "Pending assignments"
    And I should not see "Pending corrections"
    Given I am on "/admin/settings/search_settings?keyword=tabs"
    And I wait for the page to be loaded
    And I remember the value of the field "form_show_tabs"
    And I enable the menu entries "pending_assignments, pending_corrections" in the field "form_show_tabs"
    And I press "Save settings"
    And I wait for the page to be loaded
    Given I am on "/courses"
    And I wait up to 30 seconds for the element "text=Pending corrections" to appear
    When I follow "Pending assignments"
    And I wait up to 30 seconds for the element "#pending-assignment-status" to appear
    Then the URL should contain "/courses/assignments/pending"
    Given I am on "/admin/settings/search_settings?keyword=tabs"
    And I wait for the page to be loaded
    And I restore the remembered value of the field "form_show_tabs"
    And I press "Save settings"
    And I wait for the page to be loaded
    Given I am on "/courses"
    And I wait for the page to be loaded
    Then I should not see "Pending assignments"

  # mmosquera does not teach TEMP: the page opens, but not with the work of TEMP.
  Scenario: A teacher only sees the work of the courses they teach
    Given I am a teacher
    And I am on "/courses/assignments/pending"
    And I wait up to 30 seconds for the element "#pending-assignment-status" to appear
    And I wait for the page to be loaded
    Then I should not see "PNDASG Work"

  Scenario: A learner cannot see the list
    Given I am a student
    And I am on "/courses/assignments/pending"
    And I wait for the page to be loaded
    Then I should not see "PNDASG Work"

  Scenario: Delete the assignment
    Given I am a platform administrator
    And I am on course "TEMP" homepage
    And I wait for the page to be loaded
    And I follow "Assignments"
    And wait for the page to be loaded when ready
    Then I should see "PNDASG Work"
    And I click the "input.p-checkbox-input" icon in the row for "PNDASG Work"
    And I press "Delete selected"
    And I press "Yes"
    And wait for the page to be loaded when ready
    Then I should not see "PNDASG Work"
