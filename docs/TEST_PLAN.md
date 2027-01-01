# Test plan

Tester: ______  Date: ______  Version: ______  Browser: ______  Site: ______

Tick the boxes in your own copy. "Auto" names the automatic test that covers the case as well.

## Setup

- Moodle 5.0 to 5.3 with PostgreSQL or MariaDB. Debugging level DEVELOPER, as the script below needs it.
- **Never on a production system.** The cases move caches, pause tasks, change images and uninstall the plugin.
- PHP with GD and exif. For the cache cases also APCu (`apc.enabled=1`) and a Redis server that you may stop and fill.
- Cache stores, made under *Plugins > Caching > Configuration*: `localapcu` (APCu) and `testredis` (Redis with `maxmemory 64mb`).
- A copy of the site or a backup: TP-70 compares it with the state after uninstalling.
- People: a site administrator, a manager with only `tool/turbo:view`, a teacher and students. The script creates the last two.

From the Moodle root (from Moodle 5.1 on, the path starts with `public/admin`):

```bash
php admin/tool/turbo/tests/fixtures/real_site.php --learners=300 --photos=60 --logs=100000 --password=...
```

`--remove` takes everything away again. Many cases need cron: `php admin/cli/cron.php`.

## Test data

| What | Name | For |
|---|---|---|
| Course with 300 learners | "Maths & Physics: p<0.05" (`turboexam`), `turboreal1` (called `<b>Ann</b>`) to `turboreal300`, `turborealteacher` | content, exam windows |
| Page "Laboratory photos" | 60 photos of 3000 x 2000 pixels with a red corner at the top left, `photo1` to `photo8` in the eight orientations a camera can write | images |
| `moving.png` | animated image with two frames | must not be changed |
| Page "Hidden solution" | hidden from learners | caches |
| Quiz "Final exam" | opens in an hour | Exam Shield |
| 100,000 rows in the standard log | most between 8 and 18 o'clock in the last 28 days | traffic, log report |

## Automatic tests

| What | Command | Passed when |
|---|---|---|
| Unit tests | `vendor/bin/phpunit --testsuite tool_turbo_testsuite` | no failures |
| One test | `vendor/bin/phpunit --filter test_batch_goes_on` | OK |
| Browser | `php admin/tool/behat/cli/run.php --tags=@tool_turbo` | 9 scenarios passed |
| JavaScript | `node --test 'tests/js/*.test.mjs'` in the folder of the plugin, Node.js 22.15 or later | fail 0 |
| Code | `moodle-plugin-ci phpcs --max-warnings 0`, also `phplint`, `phpmd`, `phpdoc`, `validate`, `savepoints`, `mustache`, `grunt` | no error, no warning |

## Short round

- [ ] TP-01 *Site administration > Server > Turbo Performance Suite > Command Center* opens. *Run benchmark*, run cron: the number of waiting jobs
  disappears within 10 seconds, and there is a score.
- [ ] TP-02 *Next best actions*: each entry leads to a report or setting that fits it. Nothing recommends what is switched on already.
- [ ] TP-03 Open the eight tabs of *Reports* at a width of 390 pixels, light and dark. Only tables scroll sideways.
- [ ] TP-04 *Cache stores > Apply plan* moves the listed caches. Open a course as a learner, then undo the run in the Command Center. The
  configuration of the caches is as before.
- [ ] TP-05 *Exam Shield*: schedule "Exam p<0.05" for the test course, starting now. After cron, the tasks in the list are disabled. *Stop* the window:
  they are enabled again.
- [ ] TP-06 Switch on *Optimise course images*, run the task *Turbo image optimisation*. The page "Laboratory photos" shows all photos with the red corner
  where it was before, and the animated image still moves.
- [ ] TP-07 *Reports > Media*: restore one original. The picture has its old size again.
- [ ] TP-08 As the manager with `tool/turbo:view`: the reports open, there is no button that changes anything.
- [ ] TP-09 As the teacher and as the learner, open `index.php`, `report.php` and `examshield.php` of the tool directly. All are refused; without login
  they lead to the login page.
- [ ] TP-10 `php admin/tool/turbo/cli/warm_node.php --check; echo $?` prints `ready` and 0. Purge all caches: `cold` and 1.

## People with one right

Create two roles in the system context: "Turbo viewer" with `tool/turbo:view` and "Exam planner" with `tool/turbo:examshield`.

- [ ] TP-87 Mary Brindlewood is a viewer. She opens the Command Center and the reports, but not Exam Shield. She sends the form of *Run benchmark*
  that she copied from an administrator, with her own session key: refused, no job waits. Auto: `rights_and_interruptions.feature`
- [ ] TP-88 Tomash O'Greenaway is a planner. He schedules and stops a window, and neither the Command Center nor a report opens. Auto:
  `rights_and_interruptions.feature`
- [ ] TP-89 Somebody with `tool/turbo:benchmark` turns on *Profile my requests* and then loses the role. Their pages are no longer measured. Auto:
  `test_profile_my_requests_needs_the_right`

## Nobody sees what belongs to another person

Do these twice: with the plan applied, and with *Lazy load images and embeds* switched on.

- [ ] TP-20 Open the dashboard, the test course and the profile as `turboreal1`, then in another browser as `turboreal2`, the teacher and without login.
  Each page shows the own name, language and menu.
- [ ] TP-21 Two learners of different groups in an activity with separate groups see only their group.
- [ ] TP-22 A learner does not see "Hidden solution" in the course. Hide "Laboratory photos" as the teacher: the next page of the learner no longer
  has it. Show it again, rename it: the new name is there at once.
- [ ] TP-23 Change the language, the theme and the dark mode as one person. The others keep theirs.
- [ ] TP-24 Log out, then press the *Back* button and reload: the login page appears.
- [ ] TP-25 Send a form as two people at the same time. Neither gets "Your session has expired".
- [ ] TP-26 A quiz attempt, the login and the administration have no lazy images. Auto: `frontend_runtime_test`
- [ ] TP-27 Download a file of 200 MB and an export while lazy loading is on. Size and content are right.
- [ ] TP-84 Turn on *Profile my requests* as the administrator and open your profile, a course and the participants. *Slowest pages* shows the
  addresses without the number of a person or a course. Auto: `test_address_names_nobody`
- [ ] TP-85 Apply the plan for each topology. Caches of a session or of one page request are listed as skipped, never as moved. Auto:
  `test_plan_leaves_caches_of_one_person_alone`
- [ ] TP-86 Open the Command Center as the administrator, then as somebody who has only `tool/turbo:view`. The second person sees the same
  figures, but no buttons and no profiling of the first one. Auto: `test_command_center_of_two_people`

## Cache stores (administrator)

- [ ] TP-30 A site without APCu and Redis: the plan lists every cache as skipped with a reason, and *Apply plan* is not offered.
- [ ] TP-31 Delete the store `localapcu` after the plan was applied, then undo the run. All is undone, and the site works.
- [ ] TP-32 One change of a run cannot be undone because a newer one exists for the same cache. The others are undone, and the page tells how many are
  left. Auto: `test_batch_goes_on`
- [ ] TP-33 Fill Redis above 85 %: the task *Turbo Redis guard* moves the listed caches to the disk. Empty it: after a calm hour they return.
- [ ] TP-34 Stop Redis. Pages still open, the Command Center shows that Redis does not answer, and the guard ends within seconds.
- [ ] TP-35 Redis accepts the connection but never answers. The page of the report opens within 3 seconds.
- [ ] TP-36 No password of a store appears in the tables, reports and logs of the plugin.
- [ ] TP-37 Topology *Load-balanced cluster* and a single Redis store with the server `127.0.0.1`: every shared cache is listed as skipped because of
  localhost. With the address of another machine, the plan uses it. Auto: `test_no_local_redis_on_a_cluster`
- [ ] TP-38 Topology *Standalone all-in-one* with the same store: a warning above *Apply plan* asks whether several web servers run the site and links to
  the topology.
- [ ] TP-39 Map *Language string cache* to a file store and APCu yourself, in this order. The plan lists it as already right. Auto:
  `test_plan_keeps_chosen_stores`
- [ ] TP-80 Create the file store `oldstore`, map a cache to it, apply the plan, delete `oldstore`, undo. The message names `oldstore`, and the cache uses the
  default store. Auto: `test_undo_without_old_store`
- [ ] TP-81 Fill Redis so that the guard moves the caches, then stop Redis for more than an hour. The caches stay on the disk until Redis has answered for an
  hour. Auto: `test_silent_redis_is_not_calm`
- [ ] TP-82 On a running site, not with PHPUnit: map a cache to a store that answers when it is opened and refuses to be emptied, then move the cache
  away. The page reports the failure, the change is in the list all the same, and *Undo* brings the cache back to its store.

## Images

- [ ] TP-40 A CMYK photo and one with a colour profile look the same before and after. Auto: `media_optimizer_test`
- [ ] TP-41 Replace an optimised image with another one of the same name, then restore originals. The new image stays.
- [ ] TP-42 Submissions, feedback, quiz questions, profile pictures and backups are never touched, also when somebody adds their area to the setting.
- [ ] TP-43 A broken file with the ending `.jpg` is skipped with a note, and the task goes on.
- [ ] TP-44 Delete the page. The kept originals are deleted as well.
- [ ] TP-45 Name a transparent PNG file `logo.jpg` and a photo `photo.png`, both wider than 1920 pixels, and optimise them. Both open in the browser, and the
  logo is still transparent. Auto: `test_wrong_name`, `test_repair_wrong_name`
- [ ] TP-46 Start an exam window and update from 1.0.5. The task that restores images waits and says so; it runs after the window. Auto: `test_repair_waits`
- [ ] TP-90 Add `assignsubmission_onlinetext/submissions_onlinetext`, `assignfeedback_comments/feedback`, `grade/feedback` and
  `mod_lesson/essay_answers` to the areas. A learner hands in an online text with a photo of 4 MB. After the optimisation the photo has the same
  size as before. Auto: `test_protected_areas`

## Exam Shield

- [ ] TP-50 Two windows that overlap: the tasks stay paused until the second one ends. Auto: `exam_shield_test`
- [ ] TP-51 A task that was disabled before the window is still disabled afterwards.
- [ ] TP-52 Uninstall a plugin whose task is paused. The window ends normally. Auto: `test_missing_task_does_not_block`
- [ ] TP-53 Switch *Enable Turbo* off. The page says so, no scheduled window starts, and an active one ends on time.
- [ ] TP-54 A window whose time passed while cron was not running does not start late.
- [ ] TP-55 The capacity check shows the OPcache of the web server also in the output of cron.
- [ ] TP-91 Open Exam Shield in two tabs. Press *Arm now* in both, then *Stop* in both. The second *Stop* says that the window has changed, the
  history has one entry for each, and all tasks run again. Auto: `test_buttons_of_an_old_page`
- [ ] TP-92 Delete a planned window in one tab and press *Arm now* in the other. A message, no error page. Auto: `rights_and_interruptions.feature`
- [ ] TP-93 Stop the PHP process while a window starts, after the first task was paused. Cron finishes the start, and at the end every task runs
  again. The same if the window is deleted, or its time has passed. Auto: `test_start_that_broke_off`
- [ ] TP-94 Put `\tool_turbo\task\exam_shield_watch`, an empty line and a word that is no task into the list. The window ends on time. Auto:
  `test_wrong_list_of_tasks`

## Tasks and command line

- [ ] TP-60 Run each of the six tasks alone with `admin/cli/scheduled_task.php --execute=...`. None ends with an error.
- [ ] TP-61 Load above the limit: optimisation, maintenance and audits wait and say so. Exam Shield and the Redis guard still run.
- [ ] TP-62 `optimize.php --engines=nope`, `warm_node.php --stages=nope`, `exam_shield.php --enable --courseid=99999999` and `--disable --id=99999` end with an
  error and exit code 1.
- [ ] TP-63 `optimize.php --dry-run --profile=cluster_lb` changes nothing: compare the topology in the Command Center before and after.
- [ ] TP-64 Make the theme fail (a syntax error in the custom SCSS), then purge the caches. The warm-up reports the failure and tries again after an hour,
  not every two minutes. The same with two servers that run cron. Auto: `test_failed_warm_up_waits_on_each_server`
- [ ] TP-65 With log retention on, only rows older than the setting go, and never if Moodle deletes logs itself.
- [ ] TP-66 Start a job, change to another tab for a minute, come back. The number of waiting jobs is right within 10 seconds.
- [ ] TP-67 Log out in a second tab while a job waits. The page leads to the login within 10 seconds, without a row of messages. Auto: `dashboard.test.mjs`
- [ ] TP-83 Page type with two samples of 100 and 900 ms: the 95th percentile is 900 ms. *Automatic: test_percentile*
- [ ] TP-95 Write nonsense into every setting of the plugin with `admin/cli/cfg.php`. The Command Center, the topology page and a course open, and
  no image, cache or task is changed. Auto: `test_nonsense_in_every_setting`
- [ ] TP-96 Set the limit of Redis to 90 with a store that is 87 % full. The Command Center shows a warning, with 85 an alarm. Auto:
  `test_redis_limit_on_the_command_center`

## Interruptions in the browser

- [ ] TP-97 End the session of the administrator, then press *Run benchmark* and log in. The Command Center opens without an error, and the next
  click starts the job. Auto: `rights_and_interruptions.feature`
- [ ] TP-98 While a job waits, switch the network off for two minutes, or let the server answer with 503. No message appears, and the count goes on
  after the network is back. Auto: `dashboard.test.mjs`
- [ ] TP-99 Click twice on *Undo*: one question. Confirm it, go back in the browser and click again: it asks again. Auto: `dashboard.test.mjs`

## Update and removal

- [ ] TP-70 Write down the cache mappings, the disabled tasks and the checksums of the images (`contenthash` in the table `files`). Apply the plan, start a
  window, optimise the images, then uninstall Turbo. All three are as before.
- [ ] TP-71 Afterwards there is no table, setting, task, capability or user preference of the plugin.
- [ ] TP-72 Install 1.0.5, optimise the test images, update, run cron. `photo2`, `photo4`, `photo5`, `photo7` and `moving.png` are repaired. Update a second time:
  nothing changes.

## Real test

Course with 300 learners, 60 large photos, 100,000 log entries, on a site with 120 other courses.

1. Administrator: benchmark, audit, plan, image optimisation, exam window (TP-01 to TP-07).
2. Four learners and the teacher read their pages at the same time (TP-20 to TP-24).
3. Measure ten pages 20 times each before and after the plan, in turn, and compare the medians.
4. Stop Redis for five minutes. Then uninstall (TP-70).

| What is measured | Version 1.0.6, 26 December 2026 | Pass |
|---|---|---|
| Pages with content of another person, 81 pages, 9 people | 0 | 0 |
| Pages that differ with lazy loading, 92 pages, 4 people | only the attribute | 0 other |
| Median for a page without and with lazy loading | 181 and 183 ms | below 5 % more |
| Median for three pages before the plan | 242, 168, 143 ms | |
| The same with APCu | 273, 196, 188 ms (no gain on this machine) | write down honestly |
| 60 photos | 50 MB saved in one run, now 30 MB with the animated image | all visible, right way up |
| Update with 61 changed images, repair task | 0.1 s | below 1 min |
| State after uninstalling | 176 tasks, 577 settings, 61 images equal | equal |

Measured on a laptop with PHP 8.3, PostgreSQL and OPcache, all on one machine, with other work running.

## Tracing a bug

- *Command Center > Recent changes*: what Turbo changed, when, and whether it is undone. Start by undoing the last run.
- Task log of the tasks named "Turbo ...", and the events of the component `tool_turbo` in the log of the site.
- Tables: `tool_turbo_snapshots` (each change with the state before), `tool_turbo_media_log` (images), `tool_turbo_exam_windows`.
- To find out whether Turbo is the cause: switch *Enable Turbo* off, undo the changes and purge the caches.
- Common causes: cron does not run, a store was deleted or renamed, the load limit is reached all the time, PHP of cron differs from PHP of the web.
- A report needs the versions of plugin, Moodle and PHP, the topology, and the line of the task log. Leave out passwords of stores.
