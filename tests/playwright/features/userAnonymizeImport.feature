@administration @admin-user-anonymize-import
Feature: Administrative bulk user anonymization

  Scenario: Review and anonymize only the selected synthetic account through the legacy URL
    Given I am a platform administrator
    And I create an isolated account for bulk anonymization
    And I am on "/main/admin/user_anonymize_import.php"
    Then the modern bulk anonymization page is displayed
    When I upload the synthetic anonymization list
    Then the anonymization preview excludes duplicates and unknown users without changing the account
    And the anonymization API rejects execution before confirmation
    When I confirm the reviewed anonymization
    Then the synthetic account is anonymized and results are cleared when closed

  Scenario: Discard a preview without anonymizing any account
    Given I am a platform administrator
    And I create an isolated account for bulk anonymization
    And I am on "/admin/user-anonymize-import"
    When I upload the synthetic anonymization list
    And I discard the anonymization preview
    Then the isolated anonymization account remains unchanged

  Scenario: Prevent learners from accessing the anonymization API
    Given I am a student
    Then the administrative anonymization API denies access
