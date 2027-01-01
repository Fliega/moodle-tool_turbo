# Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later.
@tool @tool_turbo
Feature: Rights and interruptions in the Turbo Performance Suite
  In order to let several people look after the speed of a site
  As an administrator
  I need each of them to do only their part, and no change to happen by accident

  Background:
    Given the following "users" exist:
      | username        | firstname | lastname    |
      | marybrindlewood | Mary      | Brindlewood |
      | tomashgreenaway | Tomash    | O'Greenaway |
      | ninafarthing    | Nina      | Farthing    |
    And the following "roles" exist:
      | shortname | name         |
      | viewer    | Turbo viewer |
      | planner   | Exam planner |
    And the following "role capabilities" exist:
      | role    | tool/turbo:view | tool/turbo:examshield |
      | viewer  | allow           |                       |
      | planner |                 | allow                 |
    And the following "system role assigns" exist:
      | user            | role    |
      | marybrindlewood | viewer  |
      | tomashgreenaway | planner |

  @javascript
  Scenario: Somebody who may only look gets no buttons, and a request without a button changes nothing
    Given I log in as "marybrindlewood"
    When I visit "/admin/tool/turbo/index.php"
    Then I should see "Speed score"
    And "Run benchmark" "button" should not exist
    And Turbo refuses the page "examshield.php"
    And I visit "/admin/tool/turbo/index.php"
    When I send the Turbo action "settopology&profile=cluster_lb" without a button
    Then I should see "you do not currently have permissions"
    And I send the Turbo action "benchmark" without a button
    And I should see "you do not currently have permissions"
    And I visit "/admin/tool/turbo/index.php"
    And I should not see "manual"
    And I should see "No benchmark yet."

  Scenario: Planning exams opens nothing else, and a learner opens nothing
    Given I log in as "tomashgreenaway"
    When I visit "/admin/tool/turbo/examshield.php"
    Then I should see "Capacity right now"
    And Turbo refuses the page "index.php"
    And Turbo refuses the page "report.php?tab=redis"
    And I log out
    And I log in as "ninafarthing"
    And Turbo refuses the page "index.php"
    And Turbo refuses the page "report.php"
    And Turbo refuses the page "examshield.php"

  Scenario: After an ended session, a button leads back to the Command Center
    Given I log in as "admin"
    And I visit "/admin/tool/turbo/index.php"
    When the session of "admin" ends beside Turbo
    And I press "Run benchmark"
    And I set the field "Username" to "admin"
    And I set the field "Password" to "admin"
    And I press "Log in"
    Then I should see "No benchmark yet."
    And I press "Run benchmark"
    And I should see "Queued."

  Scenario: An exam window that is typed in after a long break is not lost without a word
    Given I log in as "tomashgreenaway"
    And I visit "/admin/tool/turbo/examshield.php"
    And I set the field "Name" to "Exam p<0.05 & more"
    When the session of "tomashgreenaway" ends beside Turbo
    And I press "Schedule a window"
    And I set the field "Username" to "tomashgreenaway"
    And I set the field "Password" to "tomashgreenaway"
    And I press "Log in"
    Then I should see "No Exam Shield windows yet."
    And I set the field "Name" to "Exam p<0.05 & more"
    And I press "Schedule a window"
    And I should see "Exam p<0.05 & more" in the "Scheduled" "table_row"

  @javascript
  Scenario: A window that somebody else has deleted cannot be started, and a cancelled question changes nothing
    Given I log in as "admin"
    And I visit "/admin/tool/turbo/examshield.php"
    And I set the field "Name" to "Final exam"
    And I press "Schedule a window"
    When I click on "Delete" "button" in the "Final exam" "table_row"
    And I click on "Cancel" "button" in the ".modal-dialog" "css_element"
    And I reload the page
    Then I should see "Scheduled" in the "Final exam" "table_row"
    When somebody else deletes the exam window "Final exam"
    And I click on "Arm now" "button" in the "Final exam" "table_row"
    Then I should see "This window has started, ended or been deleted in the meantime."
    And I should see "No Exam Shield windows yet."
