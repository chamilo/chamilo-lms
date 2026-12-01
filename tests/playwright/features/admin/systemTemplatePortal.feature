Feature: Portal ownership of system document templates
  System templates created by administrators belong to the current portal.
  Multi-portal authorization is covered in SystemTemplatePortalTest.

  @slow-scenario
  Scenario: A platform administrator can create, edit, use and delete a local template
    Given I am a platform administrator
    And I am on "/main/admin/settings.php?category=Templates&action=add"
    And I fill in "title" with "B30 portal template"
    And I fill in tinymce field "template_text" with "B30 reusable portal content"
    And I attach the file "tests/CoreBundle/fixtures/logo.png" to "template_image"
    When I press "Validate"
    Then I should see "Template added"
    And I should see "B30 portal template"
    Given I am on "/main/admin/settings.php?category=Templates"
    When I click the "a[href*='action=edit']" icon in the row for "B30 portal template"
    Then the field "title" should have value "B30 portal template"
    When I fill in "title" with "B30 edited portal template"
    And I press "Validate"
    Then I should see "Template edited"
    Given I am on course "TEMP" homepage
    And I follow "Documents"
    When I press "New document"
    Then I should see "B30 edited portal template"
    When I click the ".template-list .template-item:has-text('B30 edited portal template')" element
    Then the active tinymce editor should contain "B30 reusable portal content"
    Given I am on "/main/admin/settings.php?category=Templates"
    When I click the "a[href*='action=delete']" icon in the row for "B30 edited portal template"
    Then I should see "Please confirm your choice"
    Given I am on "/main/admin/settings.php?category=Templates"
    Then I should see "B30 edited portal template"
    When I click the "a[href*='action=delete']" icon in the row for "B30 edited portal template"
    And I press "Delete"
    Then I should see "Template deleted"
    And I should not see "B30 edited portal template"

  Scenario: A teacher cannot manage system templates
    Given I am a teacher
    When I am on "/main/admin/settings.php?category=Templates&action=add"
    Then I should not see the "input[name='title']" element
