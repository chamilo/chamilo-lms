# The session admin dashboard (/admin-dashboard) lists every course of the
# current URL. It has a search panel, open by default, that filters the list
# while typing: a partial title match that ignores case and accents ("cari"
# finds "Cariste", "ELEVATION" finds "Élévation"), and a category selector.
#
# Selecting a category keeps the courses of that category AND of every
# category below it, however deep: an administrator picks a whole branch of
# the catalogue, not one node of it. Selecting a sub-category must not bring
# back the courses of its parent.
#
# Self-contained: creates a three-level category tree
#   Adb Root ADBSRCH > Adb Child ADBSRCH > Adb Grand ADBSRCH
# and three courses:
#   Magasinier ADBSRCH          in Adb Root ADBSRCH (the root itself)
#   Cariste Élévation ADBSRCH   in Adb Grand ADBSRCH (two levels below the root)
#   Soudeur ADBSRCH             in PC Skills (a fixture category outside the tree)
# then deletes all of them at the end.
@administration
Feature: Admin dashboard course search
  Session admins find a course quickly among all the courses of the URL

  Scenario: Create the category tree
    Given I am a platform administrator
    And I am on "/main/admin/course_category.php?action=add"
    And I wait for the page to be loaded
    When I fill in the following:
      | code  | ADBROOT          |
      | title | Adb Root ADBSRCH |
    And I press "submit"
    And wait for the page to be loaded
    Then I should not see an error
    Given I am on "/main/admin/course_category.php?action=add"
    And I wait for the page to be loaded
    When I fill in the following:
      | code  | ADBCHILD          |
      | title | Adb Child ADBSRCH |
    And I select "(ADBROOT) Adb Root ADBSRCH" from "parent_id"
    And I press "submit"
    And wait for the page to be loaded
    Then I should not see an error
    Given I am on "/main/admin/course_category.php?action=add"
    And I wait for the page to be loaded
    When I fill in the following:
      | code  | ADBGRAND          |
      | title | Adb Grand ADBSRCH |
    And I select "(ADBCHILD) Adb Child ADBSRCH" from "parent_id"
    And I press "submit"
    And wait for the page to be loaded
    Then I should not see an error

  Scenario: Create the courses to search
    Given I am a platform administrator
    And I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "Cariste Élévation ADBSRCH"
    And I select administrative course category "Adb Grand ADBSRCH"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    Given I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "Magasinier ADBSRCH"
    And I select administrative course category "Adb Root ADBSRCH"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    Given I am on "/admin/course-add"
    And I wait for the page to be loaded
    And I fill in "title" with "Soudeur ADBSRCH"
    And I select administrative course category "PC Skills"
    And I select administrative course language "English"
    When I submit the administrative course creation form
    And wait very long for the page to be loaded
    # The list shown after creation is paginated by title: filter it.
    Given I am on "/admin/course-list?keyword=ADBSRCH"
    And I wait for the page to be loaded
    Then I should see "Cariste Élévation ADBSRCH"
    And I should see "Magasinier ADBSRCH"
    And I should see "Soudeur ADBSRCH"

  Scenario: A partial title, in any case and without accents, finds the course
    Given I am a platform administrator
    And I am on "/admin-dashboard"
    And I wait up to 30 seconds for the element "text=Soudeur ADBSRCH" to appear
    # Open by default: the field is usable without clicking anything first.
    When I fill in "search_title" with "cari"
    Then I should see "Cariste Élévation ADBSRCH"
    And I should not see "Soudeur ADBSRCH"
    When I fill in "search_title" with "ELEVATION adbsrch"
    Then I should see "Cariste Élévation ADBSRCH"
    And I should not see "Soudeur ADBSRCH"
    When I fill in "search_title" with "zzz-no-course-ADBSRCH"
    Then I should see "No results found"

  Scenario: A category keeps the courses of its whole sub-tree, and only them
    Given I am a platform administrator
    And I am on "/admin-dashboard"
    And I wait up to 30 seconds for the element "text=Soudeur ADBSRCH" to appear
    When I fill in "search_title" with "ADBSRCH"
    Then I should see "Cariste Élévation ADBSRCH"
    And I should see "Magasinier ADBSRCH"
    And I should see "Soudeur ADBSRCH"
    # The root: its own course, and the one two levels below it.
    When I select the dropdown option "Adb Root ADBSRCH" in "dashboard_search_category"
    Then I should see "Magasinier ADBSRCH"
    And I should see "Cariste Élévation ADBSRCH"
    And I should not see "Soudeur ADBSRCH"
    # The middle level has no course of its own: the grandchild's course still shows,
    # and the root's own course does not come back up.
    When I select the dropdown option "Adb Root ADBSRCH / Adb Child ADBSRCH" in "dashboard_search_category"
    Then I should see "Cariste Élévation ADBSRCH"
    And I should not see "Magasinier ADBSRCH"
    And I should not see "Soudeur ADBSRCH"
    When I select the dropdown option "Adb Root ADBSRCH / Adb Child ADBSRCH / Adb Grand ADBSRCH" in "dashboard_search_category"
    Then I should see "Cariste Élévation ADBSRCH"
    And I should not see "Magasinier ADBSRCH"
    # A category outside the tree.
    When I select the dropdown option "PC Skills" in "dashboard_search_category"
    Then I should see "Soudeur ADBSRCH"
    And I should not see "Cariste Élévation ADBSRCH"
    And I should not see "Magasinier ADBSRCH"

  Scenario: A student cannot reach the admin dashboard
    Given I am a student
    And I am on "/admin-dashboard"
    And I wait for the page to be loaded
    Then I should not see "Available courses in this URL"
    And I should not see "Cariste Élévation ADBSRCH"

  Scenario: Delete the courses
    Given I am a platform administrator
    And I am on "/admin/course-list?keyword=ADBSRCH"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "Cariste Élévation ADBSRCH"
    And I press "Yes"
    And I wait for the page to be loaded
    # The list does not keep the keyword after a delete: filter it again.
    Given I am on "/admin/course-list?keyword=ADBSRCH"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "Magasinier ADBSRCH"
    And I press "Yes"
    And I wait for the page to be loaded
    Given I am on "/admin/course-list?keyword=ADBSRCH"
    And I wait for the page to be loaded
    Then I click the "[title='Delete']" icon in the row for "Soudeur ADBSRCH"
    And I press "Yes"
    And I wait for the page to be loaded
    Given I am on "/admin/course-list?keyword=ADBSRCH"
    And I wait for the page to be loaded
    Then I should not see "Cariste Élévation ADBSRCH"
    And I should not see "Magasinier ADBSRCH"
    And I should not see "Soudeur ADBSRCH"

  # Bottom-up: each level is only listed on its parent's page.
  Scenario: Delete the category tree
    Given I am a platform administrator
    And I am on "/main/admin/course_category.php"
    And I wait for the page to be loaded
    And I follow "Adb Root ADBSRCH (ADBROOT)"
    And I wait for the page to be loaded
    And I follow "Adb Child ADBSRCH (ADBCHILD)"
    And I wait for the page to be loaded
    Then I click the "i.mdi-delete" icon in the row for "Adb Grand ADBSRCH"
    And confirm the popup
    And wait for the page to be loaded
    Given I am on "/main/admin/course_category.php"
    And I wait for the page to be loaded
    And I follow "Adb Root ADBSRCH (ADBROOT)"
    And I wait for the page to be loaded
    Then I click the "i.mdi-delete" icon in the row for "Adb Child ADBSRCH"
    And confirm the popup
    And wait for the page to be loaded
    Given I am on "/main/admin/course_category.php"
    And I wait for the page to be loaded
    Then I click the "i.mdi-delete" icon in the row for "Adb Root ADBSRCH"
    And confirm the popup
    And wait for the page to be loaded
    Then I should not see "Adb Root ADBSRCH"
