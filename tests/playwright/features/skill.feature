# Ported from tests/behat/features/skill.feature.
#
# - Skills are listed, created, edited, disabled and enabled on the Vue pages under
#   /admin/skill-definitions; /badge/{id}/user/{id} is the Vue page of the issued badges.
# - Every install has exactly one pre-existing skill (id 1, "Root") — this
#   feature's own "skilldis"-is-id-4 assumption (see the original's own
#   comments, kept verbatim below) holds as long as skill1/skill11/skilldis
#   are the first 3 skills created after Root, same category of assumption
#   as the documented cid=3/TEMP policy elsewhere in this suite.
# - The original's last scenario ("Set a badge to a skill") is NOT ported —
#   its own comment doubly flags it ("need to be completed once the
#   funcionality is ready" + "a mettre en commentaire", i.e. "should be
#   commented out") and it drives a canvas-based custom badge-studio editor
#   plus a file upload, a much larger and more fragile automation surface
#   than the rest of this feature for a scenario the original authors
#   already flagged as not ready. "View assigned skill skill11 to user 1"
#   carries the same disclaimer comment but is a plain page-content check,
#   not canvas-based — kept, since nothing about it looks actually broken.
Feature: Skills
  In order to use the skills
  As an administrator
  I need to be able to create skills

  Scenario: Create a skill skill1
    Given I am a platform administrator
    And I am on "/admin/skill-definitions/create"
    And I wait for the element "[name='shortCode']" to appear
    When I fill in "title" with "skill1"
    And I fill in "shortCode" with "s1"
    And I fill in "description" with "description"
    And I fill in "criteria" with "criteria"
    And I press "Save"
    Then I wait for the element "[data-testid='skill-definition-list']" to appear
    And I should see "skill1"

  Scenario: Create a second level skill
    Given I am a platform administrator
    And I remember the id of the skill "skill1"
    And I am on "/admin/skill-definitions/create?parent=SKILL_ID" with the remembered skill id
    And I wait for the element "[name='shortCode']" to appear
    When I fill in "title" with "skill11"
    And I fill in "shortCode" with "s11"
    And I fill in "description" with "description 11"
    And I fill in "criteria" with "criteria 11"
    And I press "Save"
    Then I wait for the element "[data-testid='skill-definition-list']" to appear
    And I should see "skill11"

  Scenario: Create a skill skilldis
    Given I am a platform administrator
    And I am on "/admin/skill-definitions/create"
    And I wait for the element "[name='shortCode']" to appear
    When I fill in "title" with "skilldis"
    And I fill in "shortCode" with "sdis"
    And I fill in "description" with "description"
    And I fill in "criteria" with "criteria"
    And I press "Save"
    Then I wait for the element "[data-testid='skill-definition-list']" to appear
    And I should see "skilldis"

  Scenario: Disable a skill skilldis
    Given I am a platform administrator
    And I am on "/admin/skill-definitions"
    And I wait for the element "[data-testid='skill-definition-list']" to appear
    When I click the "[data-testid='skill-definition-status']" icon in the row for "skilldis"
    And I press "Yes"
    Then the row for "skilldis" should contain "Disabled"

  Scenario: Enable a skill skilldis
    Given I am a platform administrator
    And I am on "/admin/skill-definitions"
    And I wait for the element "[data-testid='skill-definition-list']" to appear
    When I click the "[data-testid='skill-definition-status']" icon in the row for "skilldis"
    And I press "Yes"
    Then the row for "skilldis" should contain "Enabled"

  Scenario: Update a skill skill1
    Given I am a platform administrator
    And I remember the id of the skill "skill1"
    And I am on "/admin/skill-definitions/SKILL_ID/edit" with the remembered skill id
    Then the field "title" should have value "skill1"
    When I fill in "title" with "skill1 Edited"
    And I fill in "description" with "description Edited"
    And I press "Save"
    Then I wait for the element "[data-testid='skill-definition-list']" to appear
    And I should see "skill1 Edited"
    And I should not see an error

  Scenario: Structural skill is not available for manual assignment
    Given I am a platform administrator
    And I am on "/admin/skill-definitions/create"
    And I wait for the element "[name='shortCode']" to appear
    When I fill in "title" with "skillcat"
    And I fill in "shortCode" with "scat"
    And I fill in "description" with "Structural skill category"
    And I click the "input[name='acquirable']" element
    And I press "Save"
    Then I wait for the element "[data-testid='skill-definition-list']" to appear
    And I should see "skillcat"
    And I am on "/skill/assign/1"
    And I wait for the page to be loaded
    When I click the "[name='skillId']" element
    Then I should not see "skillcat"
    And I should not see an error

  Scenario: Structural skill can still be located in the skills wheel
    Given I am a platform administrator
    And I am on "/skill/wheel"
    And I wait for the page to be loaded
    When I click the "[aria-label='What skills are you looking for?']" element
    Then I should see the "[data-testid='skill-wheel-search-dialog']" element
    When I type "skillcat" into the "#skill_id" element
    And I wait for the element ".p-autocomplete-option" to appear
    And I click the ".p-autocomplete-option" element
    And I click the "[data-testid='skill-wheel-search-view-button']" element
    Then I should see the "[data-testid='skill-wheel-canvas'][data-selected-skill-id]" element
    And I should see "skillcat"
    And I should not see an error

  Scenario: Explore the advanced skills wheel
    Given I am a platform administrator
    And I am on "/skill/wheel"
    And I wait for the page to be loaded
    Then I should see the "[data-testid='skill-wheel-workspace'][data-focus-mode='false']" element
    And I should see the "[data-testid='skill-wheel-graph']" element
    And I should see the "[data-testid='skill-wheel-canvas'][data-render-mode='3d'][data-interaction-mode='overlay'][data-label-mode='adaptive'][data-tooltip-mode='rich']" element
    And I should see the "[data-skill-interaction-layer='overlay']" element
    And I remember the id of the skill "skill11"
    Then I should see the skills wheel node of the skill "skill1"
    When I activate the skills wheel node of the skill "skill1"
    Then I should see the "[data-testid='skill-wheel-canvas'][data-current-skill-id]" element
    And I should see the skills wheel node of the skill "skill11"
    When I activate the skills wheel node of the skill "skill11"
    Then I should see the "[data-testid='skill-wheel-canvas'][data-selected-skill-id]" element
    And I should see the "[data-testid='skill-wheel-inspector']" element
    And I should see the "a[href*='/admin/skill-definitions/'][href*='/edit'][href*='origin=skill-wheel']" element
    And I should see the "a[href*='/admin/skill-definitions/create'][href*='origin=skill-wheel']" element
    And I should see "skill11"
    And I should see "description 11"
    And I should not see an error

  Scenario: Open skill profiles from the advanced skills wheel
    Given I am a platform administrator
    And I am on "/skill/wheel"
    And I wait for the page to be loaded
    Then I should see the "[data-testid='skill-wheel-profiles-button']" element
    When I click the "[data-testid='skill-wheel-profiles-button']" element
    Then I should see the "[data-testid='skill-wheel-profiles-dialog']" element
    And I should see "Skill profiles"
    And I should not see an error

  Scenario: Assign skill11 to user 1
    Given I am a platform administrator
    And I remember the id of the skill "skill11"
    And I am on "/skill/assign/1?skillId=SKILL_ID" with the remembered skill id
    And I wait for the page to be loaded
    Then I fill in the following:
      | argumentation | argumentation |
    And I press "Save"
    And I wait for the page content to settle
    Then I should see "Skill acquired"
    And I should not see an error

  Scenario: Remove manually assigned skill11 from user 1
    Given I am a platform administrator
    And I remember the id of the skill "skill11"
    And I am on "/skill/assign/1?skillId=SKILL_ID" with the remembered skill id
    And I wait for the page to be loaded
    Then I should see "Skill acquired"
    And I should see "Remove"
    When I press "Remove"
    And I press "Yes"
    And I wait for the page content to settle
    Then I should not see "Skill acquired"
    And I should not see an error

  Scenario: Reassign removed skill11 to user 1
    Given I am a platform administrator
    And I remember the id of the skill "skill11"
    And I am on "/skill/assign/1?skillId=SKILL_ID" with the remembered skill id
    And I wait for the page to be loaded
    Then the field "argumentation" should have value "argumentation"
    When I press "Save"
    And I wait for the page content to settle
    Then I should see "Skill acquired"
    And I should not see an error

  Scenario: View assigned skill skill11 to user 1
    Given I am a platform administrator
    And I remember the id of the skill "skill11"
    And I am on "/badge/SKILL_ID/user/1" with the remembered skill id
    And I wait for the page to be loaded
    Then I should see "Skill acquired"
    And I should see "John Doe"

  # The Remove button of the issued badge page confirms and removes in place, then goes back to the
  # learner report it was opened from, instead of sending the user to the assignment page.
  Scenario: Remove skill11 from user 1 on the issued badge page
    Given I am a platform administrator
    And I remember the id of the skill "skill11"
    And I am on "/main/skills/issued_all.php?skill=SKILL_ID&user=1&origin=%2Freporting%2Flearners%2F1" with the remembered skill id
    And I wait for the page to be loaded
    When I press "Remove"
    And I press "Yes"
    Then the URL should contain "/reporting/learners/1"
    And I should not see an error
