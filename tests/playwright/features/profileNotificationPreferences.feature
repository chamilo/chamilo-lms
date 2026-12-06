@common
Feature: Profile mail notification preferences
  The notification fields remain hidden on a default installation unless the administrator enables them.

  # The enabled, editable and read-only cases are covered by the AccountNotificationPreferences
  # HTTP integration tests; this browser check deliberately avoids changing shared extra-field configuration.
  Scenario Outline: Hidden notification preferences stay hidden in the profile
    Given I am logged as "<username>"
    And I am on "/account/edit"
    And I wait for the page to be loaded
    Then I should see the "button[name='update_profile']" element
    And I should not see the "#profile_mail_notify_invitation" element
    And I should not see the "#profile_mail_notify_message" element
    And I should not see the "#profile_mail_notify_group_message" element

    Examples:
      | username  |
      | acostea   |
      | mmosquera |
