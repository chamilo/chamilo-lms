@common @admin @lot08b
Feature: Notification event administration
  Scenario: Create, edit and delete an account expiration notification
    Given I am a platform administrator
    When I am on "/main/notification_event/list.php"
    And I create a notification event for this scenario
    Then I can edit the notification event without changing its type
    And I can delete the notification event from the Vue list

  Scenario: The justification selector is available only for justification expiration
    Given I am a platform administrator
    When I am on "/main/notification_event/add.php"
    And I select the justification expiration event type
    Then I should see the "#notification-event-justification" element
    When I select the account expiration event type
    Then I should not see the "#notification-event-justification" element

  Scenario: Students cannot manage notification events
    Given I am a student
    When I am on "/admin/notification-events"
    Then I should not see the "[data-testid='notification-event-list']" element
    And I should not see the "[data-testid='notification-event-add']" element
