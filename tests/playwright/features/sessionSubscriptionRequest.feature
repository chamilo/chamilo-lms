# Session subscription requests (workflows.session_subscription_requests_enabled): a learner asks for
# a session from the sessions catalogue, their student boss approves, then an administrator does, and
# only then is the learner subscribed. Needs the seeded users acostea (learner) and abaggins (boss).
# The scenarios build on each other and undo everything at the end.
Feature: Session subscription requests

  Scenario: An administrator enables the feature
    Given I am a platform administrator
    And I am on "/admin/settings/search_settings?keyword=session_subscription_requests_enabled"
    When I select "Yes" from "form_session_subscription_requests_enabled"
    And I press "Save settings"
    And I wait very long for the page to be loaded

  Scenario: An administrator links the learner to the student boss
    Given I am a platform administrator
    And I resolve the user id for "abaggins"
    And I am on "/admin/hrm-users/USER_ID" with the resolved user id
    And I wait very long for the page to be loaded
    And I fill in "q" with "acostea"
    And I press "Search"
    And I click the "[id^='hrm-add-']" element
    And I press "hrm_save"
    And I click the ".p-confirmdialog-accept-button" element
    Then I should see "Changes saved"

  Scenario: An administrator creates a session that has to be requested
    Given I am a platform administrator
    And I am on "/admin/session-add"
    And I wait very long for the page to be loaded
    And I wait for the element ".advanced-settings__toggle" to appear
    And I fill in "title" with "E2E subscription request"
    And I wait for the element ".advanced-settings__toggle" to appear
    And I click the ".advanced-settings__toggle:has(.mdi-chevron-right)" element if it is present
    And I select the dropdown option "Request approved by the student boss, then by an administrator" in "subscription_request_mode"
    And I fill in "subscription_terms" with "E2E terms to accept"
    And I press "session_add_submit"
    And I wait very long for the page to be loaded

  Scenario: The learner has to accept the terms, then requests the session
    Given I am a student
    And I am on "/catalogue/sessions"
    And I wait very long for the page to be loaded
    When I click the ".course-card:has-text('E2E subscription request') button[name^='request_session_']" element
    Then I should see "E2E terms to accept"
    When I press "Send request"
    Then I should see "You have to accept the terms first."
    When I check "terms_accepted"
    And I press "Send request"
    Then I should see "Waiting for superior"
    When I am on "/session-subscription/mine"
    Then I should see "E2E subscription request"
    And I should see "Waiting for superior"

  Scenario: The learner cannot reach the administrators' queue
    Given I am a student
    And I am on "/session-subscription/queue"
    And I wait very long for the page to be loaded
    Then I should not see "E2E subscription request"

  Scenario: The link sent to the student boss opens without logging in
    Given I am logged as "abaggins"
    And I am on "/resources/messages"
    And I follow "A session subscription request needs your approval"
    When I log out and open the link "/session-subscription/decide/" shown on the page
    Then I should see "E2E subscription request"
    And I should see "Approve"

  Scenario: The student boss approves
    Given I am a student boss
    And I am on "/session-subscription/approvals"
    And I wait very long for the page to be loaded
    Then I should see "E2E subscription request"
    And I should see "Waiting for superior"
    And I should see "Seats occupation"
    When I click the "button[name^='approve_']" element
    And I click the ".p-confirmdialog-accept-button" element
    Then I should not see "E2E subscription request"

  Scenario: The administrator approves and the learner is subscribed
    Given I am a platform administrator
    And I am on "/session-subscription/queue"
    And I wait very long for the page to be loaded
    Then I should see "E2E subscription request"
    When I click the "a[href*='/session-subscription/queue?sid=']" element
    Then I should see "All sessions"
    When I click the "button[name^='approve_']" element
    And I click the ".p-confirmdialog-accept-button" element
    Then I should not see "E2E subscription request"

  Scenario: The learner sees the approval
    Given I am a student
    And I am on "/session-subscription/mine"
    And I wait very long for the page to be loaded
    Then I should see "Approved"

  Scenario: Clean up
    Given I am a platform administrator
    And I am on "/admin/session-list"
    And I wait very long for the page to be loaded
    And I delete the session "E2E subscription request" if present
    And I resolve the user id for "abaggins"
    And I am on "/admin/hrm-users/USER_ID" with the resolved user id
    And I wait very long for the page to be loaded
    And I click the "[id^='hrm-remove-']" element
    And I press "hrm_save"
    And I click the ".p-confirmdialog-accept-button" element
    Then I should see "Changes saved"
    And I am on "/admin/settings/search_settings?keyword=session_subscription_requests_enabled"
    When I select "No" from "form_session_subscription_requests_enabled"
    And I press "Save settings"
    And I wait very long for the page to be loaded
