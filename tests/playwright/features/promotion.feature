Feature: Promotions
  In order to use the promotion feature
  As an administrator
  I need to be able to create a promotion

  Scenario: Create a promotion
    Given I am a platform administrator
    # A promotion needs a career. career.feature deletes its own, so this feature creates one.
    And I am on "/admin/careers/add"
    And I wait for the element "[name='title']" to appear
    And I fill in "title" with "PromoCareer"
    And I press "Save"
    And I wait for the element "[title='Edit']" to appear
    When I am on "/admin/promotions/add"
    And I wait for the element "[name='title']" to appear
    And I fill in "title" with "Developer"
    And I select the dropdown option containing "PromoCareer" in "career-parent"
    And I fill in tinymce field "career-description" with "Promotion Description"
    And I press "Save"
    Then I wait for the element "[title='Edit']" to appear
    And I should see "Developer"
    And I should not see an error

  Scenario: Edit a promotion
    Given I am a platform administrator
    And I am on "/admin/promotions"
    And I wait for the element "[title='Edit']" to appear
    When I click the "[title='Edit']" icon in the row for "Developer"
    Then the field "title" should have value "Developer"
    When I fill in tinymce field "career-description" with "Promotion Description edited"
    And I press "Save"
    Then I wait for the element "[title='Edit']" to appear
    And I should see "Promotion Description edited"

  Scenario: Copy a promotion
    Given I am a platform administrator
    And I am on "/admin/promotions"
    And I wait for the element "[title='Copy']" to appear
    When I click the "[title='Copy']" icon in the row for "Developer"
    And I press "Yes"
    Then I should see "Developer Copy"
    And I should not see an error

  Scenario: Delete a promotion
    Given I am a platform administrator
    And I am on "/admin/promotions"
    And I wait for the element "[title='Delete']" to appear
    When I click the "[title='Delete']" icon in the row for "Developer Copy"
    And I press "Yes"
    Then I should not see "Developer Copy"
    When I click the "[title='Delete']" icon in the row for "Developer"
    And I press "Yes"
    Then I should not see "Developer"
