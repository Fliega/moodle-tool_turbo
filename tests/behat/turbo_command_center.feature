# Copyright 2026 Fliega (https://github.com/Fliega). GNU GPL v3 or later.
@tool @tool_turbo
Feature: Turbo Command Center
  In order to keep Moodle fast during exams
  As an administrator
  I need to measure the site, review reports and schedule Exam Shield windows

  Background:
    Given the following "courses" exist:
      | fullname                 | shortname | category |
      | Grundlagen der Statistik | STAT101   | 0        |
      | Advanced Networking      | NET201    | 0        |

  Scenario: Run a benchmark and see the speed score
    Given I log in as "admin"
    And I visit "/admin/tool/turbo/index.php"
    Then I should see "Command Center"
    And I should see "No benchmark yet."
    When I press "Run benchmark"
    Then I should see "Queued."
    And I run all adhoc tasks
    And I visit "/admin/tool/turbo/index.php"
    And I should see "Speed score"
    And I should not see "No benchmark yet."

  @javascript @accessibility
  Scenario: Reports and the topology selector are reachable and accessible
    Given I log in as "admin"
    And I visit "/admin/tool/turbo/index.php"
    Then the page should meet accessibility standards
    When I visit "/admin/tool/turbo/report.php?tab=blueprint"
    Then I should see "php.ini / opcache.ini"
    And the page should meet accessibility standards
    When I visit "/admin/tool/turbo/report.php?tab=traffic"
    Then I should see "The traffic map is learned overnight."
    When I visit "/admin/tool/turbo/index.php?view=topology"
    Then I should see "Load-balanced cluster"
    And the page should meet accessibility standards

  Scenario: Schedule and delete an Exam Shield window
    Given I log in as "admin"
    And I visit "/admin/tool/turbo/examshield.php"
    Then I should see "Capacity right now"
    And I should see "No Exam Shield windows yet."
    When I set the field "Name" to "Klausur Statistik"
    And I press "Schedule a window"
    Then I should see "Exam Shield window scheduled."
    And I should see "Klausur Statistik"
    And I should see "Scheduled"

  Scenario: The Command Center needs its own capability
    Given the following "users" exist:
      | username | firstname | lastname |
      | lena     | Lena      | Müller   |
    And the following "roles" exist:
      | shortname | name            |
      | viewer    | Settings viewer |
    And the following "role capabilities" exist:
      | role   | moodle/site:configview |
      | viewer | allow                  |
    And the following "system role assigns" exist:
      | user | role   |
      | lena | viewer |
    When I log in as "admin"
    And I visit "/admin/search.php"
    Then I should see "Command Center"
    And I log out
    And I log in as "lena"
    And I visit "/admin/search.php"
    And I should not see "Command Center"
