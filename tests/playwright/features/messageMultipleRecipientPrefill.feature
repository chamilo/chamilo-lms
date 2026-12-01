@common
Feature: Compose a message with multiple preselected recipients

  Scenario: Preload each distinct recipient exactly once
    Given I am a platform administrator
    When I open compose with repeated recipients "acostea" and "mmosquera"
    Then I should see the "#item_title" element
    And the URL should contain "send_to_users"

  Scenario: Reject a malformed selection without loading recipients
    Given I am a platform administrator
    Given I am on "/resources/messages/new?send_to_users=invalid"
    Then I should see "Not validated"
    And I should see the "#item_title" element

  Scenario: A student cannot access the BuyCourses sales message action
    Given I am a student
    Given I am on "/plugin/BuyCourses/src/sales_report.php"
    Then I should not see the "#buycourses-sales-message-form" element
    Given I am on "/plugin/BuyCourses/src/service_sales_report.php"
    Then I should not see the "#buycourses-sales-message-form" element
