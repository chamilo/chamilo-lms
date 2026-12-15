@common @tools
Feature: Native video playback bookmarks in learning paths
  Scenario Outline: A learner restores and updates a bookmark in either player
    Given I am a student
    And I open a native video learning path in "<mode>" mode
    Then the native video should resume at 35 seconds
    When I seek the native video to 62 seconds
    And I reload the native video learning path
    Then the native video should resume at 62 seconds
    When I navigate "next" in the video learning path
    And I navigate "previous" in the video learning path
    Then the native video should resume at 62 seconds
    When I seek the native video to 0 seconds
    And I reload the native video learning path
    Then the native video should resume at 0 seconds

    Examples:
      | mode     |
      | embedded |
      | impress  |
