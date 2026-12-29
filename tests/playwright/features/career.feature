Feature: Career
    In order to use the careers
    As an administrator
    I need to be able to manage careers

  Scenario: Create a career
    Given I am a platform administrator
    And I am on "/main/admin/career_dashboard.php"
    Then I should not see an error
    When I am on "/admin/careers/add"
    And I wait for the element "[name='title']" to appear
    And I fill in "title" with "Developer"
    And I fill in tinymce field "career-description" with "Description"
    And I press "Save"
    Then I wait for the element "[title='Edit']" to appear
    And I should see "Developer"
    And I should not see an error

  Scenario: Edit a career
    Given I am a platform administrator
    And I am on "/admin/careers"
    And I wait for the element "[title='Edit']" to appear
    When I click the "[title='Edit']" icon in the row for "Developer"
    Then the field "title" should have value "Developer"
    When I fill in tinymce field "career-description" with "Description edited"
    And I press "Save"
    Then I wait for the element "[title='Edit']" to appear
    And I should see "Description edited"

  Scenario: Copy a career
    Given I am a platform administrator
    And I am on "/admin/careers"
    And I wait for the element "[title='Copy']" to appear
    When I click the "[title='Copy']" icon in the row for "Developer"
    And I press "Yes"
    Then I should see "Developer Copy"
    And I should not see an error

  Scenario: Delete a career
    Given I am a platform administrator
    And I am on "/admin/careers"
    And I wait for the element "[title='Delete']" to appear
    When I click the "[title='Delete']" icon in the row for "Developer Copy"
    And I press "Yes"
    Then I should not see "Developer Copy"
    When I click the "[title='Delete']" icon in the row for "Developer"
    And I press "Yes"
    Then I should not see "Developer"
