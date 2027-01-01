<!-- Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later. -->
# Changelog

## 1.0.8 (2027-01-01)

Exam Shield:

- When cron and a person started the same window at the same moment, or after a double click, tasks could stay paused after the exam. A
  window starts only once now. If a start breaks off, the tasks it has paused come back at the end.
- *Stop* or *Arm now* on a page that was still open from before could start a finished window again or change the history. The page now says
  that the window has changed in the meantime. A window that somebody else has deleted no longer leads to an error page.
- The task that starts and ends the windows cannot be paused any more, even if it is in the list. With it in the list, no window ever ended.

Privacy and rights:

- The profiler stored the number of a user when it was part of the address of a page. It stores a 0 in its place. The update cleans the addresses stored
  before.
- *Profile my requests* stops when the person loses the right to run the benchmark.
- Images in online text submissions, in feedback comments, in feedback of the gradebook and in lesson essays are never optimised, also if somebody adds
  these areas to the setting. Until now, only submitted files and annotated PDFs were protected in every case.

Command Center:

- After a login that had ended, a button led to an error about a missing session key. It leads back to the Command Center.
- One lost connection stopped the count of waiting jobs and opened an error message. The page goes on by itself. It no longer keeps the login
  alive while nobody works with it.
- A double click on *Undo* asked twice, and after going back in the browser *Undo* no longer asked at all.
- *Undo* failed when the old store was back but emptying the cache reported an error.
- The state of Redis follows the limit in the settings. It always used 85 %.
- A load limit that is not a number counts as not set. Background work waited for ever.
- Counts of one read correctly, for example "Images waiting: 1".

## 1.0.7 (2026-12-31)

- Slow pages: with few samples, the 95th percentile could lie below the average. It is now the slowest sample until there are more than twenty.
- Database report: the age of the oldest log entry reads well for one day too.

## 1.0.6 (2026-12-26)

Images:

- Photos taken with a mirrored camera or turned by the camera could come out in the wrong direction. Animated PNG and WebP images lost their movement, CMYK photos
  their colours, and photos with a colour profile looked pale. All are handled correctly now, or left as they are. After the update, a
  background task restores the originals of images that were changed wrongly. It waits while the server is busy or an exam window is active.
- An image whose name does not match its content, such as a PNG file named `photo.jpg`, was stored in the format of its name and lost its
  transparency. It keeps its own format now. A result that cannot be read is never stored.

Cache stores and undo:

- *Apply plan* never changed anything, because no store was accepted as suitable. It works now.
- On a cluster, the plan no longer uses a Redis on localhost or a socket. Each web server would have had its own version of roles and
  hidden activities. For a single server, the page asks to check the topology before such a plan is applied. A remote database together with
  dataroot on a network file system is recognised as a cluster also with sessions in the database.
- A cache that already has a store of the right kind keeps its stores. The plan replaced such mappings.
- The setting *Apply the cache store plan automatically* said that the maintenance task applies the plan. Only `cli/optimize.php` does.
- An undo works when the previous store was deleted, and the message names it. A change stays on record when emptying the cache failed. When one request changed the
  same store twice, the second record had a wrong previous state.
- The Redis guard no longer moves caches back to a Redis that does not answer, and the calm hour starts again when memory use rises in between.
- Undoing the changes of one run stopped at the first change that could not be undone. The others are undone now, and the page says how many are left.
- Changes to a cache, store or task that no longer exists count as undone, and no longer keep other tasks paused.
- Uninstalling also deletes the preference *Profile my requests* of the users.

Measurements:

- The speed score and the capacity check of Exam Shield judged the PHP settings of cron instead of those of the web server, and recommended to
  switch on OPcache although it was on. They use what the pages of Turbo saw last.
- A Redis server that does not answer held up pages and tasks for a long time. It is given up after a second and shown as a fault.
- In a container, the free memory is never higher than the memory limit.

Tasks and command line:

- Exam Shield: with *Enable Turbo* switched off, scheduled windows no longer start. A window that is active still ends.
- After a failed warm-up, the next attempt waits an hour instead of two minutes, on each server that runs cron. The warm-up no longer builds the theme again when it is there.
- Old temporary folders are deleted although some of them cannot be read.
- Names such as "p<0.05" of exam windows and courses are shown in full.
- Unknown engines, stages, courses and window numbers are refused with exit code 1. Before, the scripts did nothing and reported success.
  `optimize.php --dry-run --profile=...` no longer changes the stored topology.
- The Command Center notices the end of a job also when its tab was in the background.

## 1.0.5 (2026-12-26)

- All labels of the database report, the traffic map and the list of images come from the language file and can be translated.

## 1.0.4 (2026-12-26)

- The database report no longer counts every row of the standard log and the task log, which could take minutes on large sites. It shows an approximate number for tables with more than 10,000 rows.

## 1.0.3 (2026-12-25)

- The page profiler stores the duration of a request. Earlier releases stored the current time instead, so averages, the 95th percentile, the slowest pages and the database share were wrong. The upgrade deletes these samples.
- The JavaScript warm-up also reaches nodes with a private address or an unusual port, for example with `--baseurl=http://127.0.0.1`. Moodle blocks such addresses by default, so these nodes were never reported as ready.
- Exam Shield: the page and `--status` list active windows first, then the scheduled ones by start time. With more than 30 scheduled windows, the active window was missing and could not be stopped on the page.
- Exam Shield: a window with too many courses is refused with a clear message instead of a database error.
- Undoing an image optimisation, also during uninstallation, no longer overwrites an image that was replaced by a new one in the meantime.
- Optimised images keep the user who uploaded them.
- On small screens, the traffic report no longer widens the whole page, and the server blueprint and image tables keep readable columns. The warning about unlimited logs in the database report has enough contrast.

## 1.0.2 (2026-12-23)

Security and privacy release.

- Redis connections respect the encryption settings of the cache store and of `$CFG->session_redis_encrypt`. The password is only sent over TLS when encryption is configured, and such servers are no longer shown as unreachable.
- Lazy loading returns the page unchanged when an image tag is too long to process, reads quoted attribute values correctly, and leaves scripts, styles, text areas and comments alone.
- The cache router chooses APCu only for caches that core allows to differ between nodes. Settings, capabilities and other shared caches belong in Redis or the default store.
- Undo records of cache stores contain only the serializer and compressor, no longer the password. The upgrade cleans existing records. Undoing keeps connection settings that were changed in the meantime. If your Redis store has a password and you used the serializer fix, consider changing the password, because old database backups can still contain it.
- Exam Shield: when windows overlap, paused tasks stay paused until the last window ends. One window or task with a problem no longer blocks the others.
- Originals of optimised images are deleted from the vault after the image or its course was deleted.
- Accessibility: the match bars of the topology page tell screen readers their value.

## 1.0.1 (2026-12-11)

- Every Turbo action is now logged as an event: benchmarks, applied and undone changes, warm-ups, Exam Shield windows (scheduled, armed, disarmed, deleted), image optimisation and restore (in the course context), topology and profiling changes, database maintenance, pruning, and page views.
- Automatic changes from cron and the command line are logged with user 0 and marked as automatic.
- Exam Shield durations use correct labels ("1 hour", "1 hour 30 mins"); the form used a core string that does not exist.

## 1.0.0 (2026-12-11)

First release for Moodle 5.0 to 5.3.

- Command Center with speed score, score history, next best actions and one-click undo.
- Topology detection for five deployment profiles, with manual override.
- Hardware benchmark: disk, dataroot, database and Redis latency, CPU.
- Cache warmer with node readiness check (`cli/warm_node.php --readiness`) and automatic warm-up after purges.
- Cache store router that maps definitions to node-local, shared or disk stores by profile.
- Redis guardian with pressure demotion, restore, serializer and compressor fix.
- Exam Shield: capacity check, task pause and exam pre-warm for scheduled windows.
- Media optimiser for course images, with a vault of originals.
- Lazy loading and resource hints for course pages.
- Database audit, quiet-window ANALYZE and optional table rebuilds.
- Bottleneck profiler, traffic heat map, server blueprint and session lock audit.
