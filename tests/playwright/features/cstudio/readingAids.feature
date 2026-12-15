@cstudio @cstudio-reading-aids
Feature: Reading aids in published Chamidoc Studio content
  Learners can choose line colors and increased word spacing without changing authored HTML or requiring LMS access.

  Scenario: Reading aids follow wrapped lines and can be restored or disabled
    Given I open the CStudio reading aids fixture with highlight support
    Then both CStudio reading aids are off
    When I enable CStudio colored lines
    Then CStudio text is highlighted by visual line without changing the content
    When I enable CStudio word spacing
    Then CStudio word spacing is increased
    And CStudio text is highlighted by visual line without changing the content
    When I resize the CStudio reading text and add another block
    Then CStudio reading highlights follow the new layout and content
    When I reopen the CStudio reading aids fixture
    Then both CStudio reading aids are restored
    When I disable both CStudio reading aids
    Then both CStudio reading aids are off

  Scenario: Browsers without custom highlights can still increase word spacing
    Given I open the CStudio reading aids fixture without highlight support
    Then CStudio colored lines are unavailable
    When I enable CStudio word spacing
    Then CStudio word spacing is increased
