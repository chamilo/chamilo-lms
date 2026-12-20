@common @responsive-videos
Feature: Responsive embedded course videos
  Scenario: Fixed-width video embeds shrink without changing unrelated frames
    Given an isolated HTML document with fixed-width and responsive video embeds
    When responsive course video sizing is applied
    Then the videos should fit the document at mobile and desktop widths
    And unrelated, positioned and isolated frames should remain unchanged
