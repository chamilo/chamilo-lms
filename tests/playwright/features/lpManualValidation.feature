# A "manual validation" item is a learning path document that is only completed when the learner
# clicks "I have completed this step" under its content: opening it is not enough. The teacher turns
# a document into one (and back) from the builder, and the gradebook list view can highlight in
# yellow the learners who validated one (setting gradebook_highlight_manual_validation).
# The @settings-lpManualValidation guard restores that setting after the last scenario.
@common @tools @settings-lpManualValidation
Feature: Learning path manual validation item
  In order to let learners declare they finished a step
  As a teacher
  I want an item that only the learner's button completes, and to see who used it in the gradebook

  # More than 90 s on a CI runner. The next scenarios need the course and the learning path that it creates.
  @slow-scenario
  Scenario: Create an isolated course with a learner and a learning path holding a document
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "LPMANUALVAL"
    And I select administrative course category "Language skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    # The course list is sorted by title and paginated: search the course rather than expecting
    # it on the first page.
    And I am on "/admin/course-list?keyword=LPMANUALVAL"
    And I wait for the page to be loaded
    Then I wait up to 60 seconds for the element "text=LPMANUALVAL" to appear
    And I resolve the numeric id of course "LPMANUALVAL"
    Given I subscribe "acostea" to the course "LPMANUALVAL" with status 5
    And I am on course "LPMANUALVAL" homepage
    And I wait for the page to be loaded
    And I follow "Learning paths"
    And I wait for the page content to settle
    And I press "Create new learning path"
    And I wait for the page to be loaded
    And I fill in "lp-title" with "Manual validation lesson"
    And I press "Continue"
    And I wait for the page to be loaded
    And I press "Create a new document"
    And wait for the page to be loaded when ready
    When I fill in the following:
      | Title | Final check |
    And I fill in the active tinymce editor with "Read the whole lesson before validating"
    And I press "Save"
    And wait for the page to be loaded when ready
    Then I should see "Final check"
    And I am on course "LPMANUALVAL" homepage
    And I wait for the page to be loaded
    And I follow "Learning paths"
    And I wait for the page content to settle
    When I press "Show"
    Then I should see an icon with title "Hide"

  # Both directions, from the button under the item name in the left column of the builder.
  Scenario: The teacher turns the document into a manual validation item and back
    Given I am a platform administrator
    And I am on course "LPMANUALVAL" homepage
    And I wait for the page to be loaded
    And I follow "Learning paths"
    And I wait for the page content to settle
    And I click the "a[title='Edit learnpath']" icon in the LP panel for "Manual validation lesson"
    And wait for the page to be loaded when ready
    When I click the "button[name='lp_item_manual_validation'][title='Turn into a manual validation item']" element
    Then I wait for the element "button[name='lp_item_manual_validation'][title='Turn into a standard document']" to appear
    When I click the "button[name='lp_item_manual_validation'][title='Turn into a standard document']" element
    Then I wait for the element "button[name='lp_item_manual_validation'][title='Turn into a manual validation item']" to appear
    When I click the "button[name='lp_item_manual_validation'][title='Turn into a manual validation item']" element
    Then I wait for the element "button[name='lp_item_manual_validation'][title='Turn into a standard document']" to appear

  # Opening the item must not complete it: the button is still offered until the learner clicks it.
  Scenario: The learner completes the item only by clicking its button
    Given I am a student
    And I am on course "LPMANUALVAL" homepage
    And I wait for the page to be loaded
    And I follow "Learning paths"
    And I wait for the page content to settle
    And I follow "Manual validation lesson"
    And wait for the page to be loaded when ready
    Then I wait for the element "button[name='manual_validation']" to appear
    And I should not see "You have indicated that you have completed this step."
    When I click the "button[name='manual_validation']" element
    Then I wait for the element ".lp-runtime-manual-validation p" to appear
    And I should see "You have indicated that you have completed this step."
    And I should not see the "button[name='manual_validation']" element

  Scenario: Without the setting, the gradebook list view highlights nobody
    Given I am a platform administrator
    And I am on "/admin/settings/gradebook"
    And I wait for the page to be loaded when ready
    And I select "No" from "form_gradebook_highlight_manual_validation"
    And I press "Save settings"
    And I wait for the page to be loaded when ready
    And I am on course "LPMANUALVAL" homepage
    And I wait for the page to be loaded
    And I follow "Assessments"
    And I wait for the page content to settle
    And I click the "[title='List view']" element
    And wait for the page to be loaded when ready
    Then I should see "acostea"
    And I should not see the "#gradebook-flat-manual-validation-legend" element
    And I should not see the "tr.gradebook-flat-row--manual-validation" element

  Scenario: With the setting, the learner who validated the item is highlighted in yellow
    Given I am a platform administrator
    And I am on "/admin/settings/gradebook"
    And I wait for the page to be loaded when ready
    And I select "Yes" from "form_gradebook_highlight_manual_validation"
    And I press "Save settings"
    And I wait for the page to be loaded when ready
    And I am on course "LPMANUALVAL" homepage
    And I wait for the page to be loaded
    And I follow "Assessments"
    And I wait for the page content to settle
    And I click the "[title='List view']" element
    And wait for the page to be loaded when ready
    Then I should see "Learners who validated at least one manual validation item are highlighted in yellow."
    And I should see the "tr.gradebook-flat-row--manual-validation:has-text('acostea')" element

  Scenario: Delete the isolated course
    Given I am a platform administrator
    And I am on "/admin/course-list?keyword=LPMANUALVAL"
    And I wait for the page to be loaded
    When I click the "[title='Delete']" icon in the row for "LPMANUALVAL"
    And I press "Yes"
    And I wait for the page to be loaded
    Then I should not see "LPMANUALVAL"
