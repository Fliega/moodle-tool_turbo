<!-- Copyright 2026 Fliega (https://github.com/Fliega). GNU GPL v3 or later. -->
# Turbo Performance Suite

Measure, tune and protect a Moodle site from one admin page.

![Moodle 5.0 to 5.3](https://img.shields.io/badge/Moodle-5.0%20to%205.3-f98012)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)
[![Moodle Plugin CI](https://github.com/Fliega/moodle-tool_turbo/actions/workflows/ci.yml/badge.svg)](https://github.com/Fliega/moodle-tool_turbo/actions/workflows/ci.yml)
![License GPL v3](https://img.shields.io/badge/license-GPL%20v3-blue)

Slow Moodle sites are rarely slow for one reason. OPcache is too small, caches sit on a network share, Redis evicts sessions under load, a backup task starts in the middle of an exam, course pages ship twenty full-size photos. Each fix is documented somewhere; finding which ones matter on *this* server is the hard part.

Turbo Performance Suite (`tool_turbo`) detects how your site is deployed, measures it, gives it a speed score and a short list of what to fix first. The safe fixes are one click away and every change it makes can be undone. Before a big online exam, Exam Shield checks capacity, pauses heavy background work and pre-loads the exam courses into the cache.

It is written for administrators of busy sites: universities, schools and companies running exams with hundreds or thousands of people at the same time.

## Features

- **Command Center.** Speed score out of 100 across caching, runtime, database, front end and media; score history; next best actions; status of every engine; recent changes with undo.
- **Topology detection.** Recognises five deployment profiles (shared hosting, all-in-one server, external database, load-balanced cluster, containers) from evidence on the node, with manual override. Every engine calibrates itself to the profile.
- **Benchmark.** Disk and dataroot I/O, database and Redis round trips, CPU, OPcache hit rate, sampled server time.
- **Cache warmer.** Rebuilds theme CSS, JavaScript bundles, language strings and course caches after a purge or deployment, in batches that pause under load. `cli/warm_node.php --readiness` lets a load balancer or Kubernetes probe hold traffic until a node is warm.
- **Cache store router.** Plans which cache definitions belong in node-local RAM (APCu, only for caches that core allows to differ between nodes), shared RAM (Redis) or disk for your topology, using only stores you created, and applies the plan with one click.
- **Redis guardian.** Watches memory and evictions, moves large rebuildable caches to disk under pressure so sessions keep their memory, restores them later, and switches stores to igbinary and zstd.
- **Exam Shield.** Scheduled exam windows with a capacity check (OPcache, Redis, database connections, load), automatic pause of backups, analytics, search indexing and other heavy tasks, and a pre-warm of the exam courses, quiz settings and questions. Everything returns to normal when the window ends, or the last one if windows overlap.
- **Media optimiser.** Downsizes oversized course images and removes camera metadata. File names, formats and links stay the same; every original is kept in a vault as long as the image exists.
- **Front-end accelerator.** Lazy loading for images and embeds on course pages, and preconnect hints for the video or H5P hosts you use. Quiz attempts, login and admin pages are never touched.
- **Database tuner.** Schema check for missing indexes, table sizes, statistics refresh and optional table rebuilds in quiet windows only.
- **Bottleneck profiler.** Samples a share of page views and ranks the slowest page types and components by p95, database time and memory. Admins can profile their own requests on demand.
- **Traffic learner.** Learns the quiet hours of the week from 30 days of activity, so maintenance runs when nobody is studying.
- **Server blueprint.** Recommended `php.ini`, `redis.conf` and database settings sized from the measured RAM, ready to copy.
- **Session lock audit.** Checks the session handler and lock settings that make parallel AJAX calls queue up.

## Use cases

- A university runs a 1,400-student statistics exam at 08:30. Exam Shield is armed the evening before: backups move out of the way and the course is in cache before the first login.
- A cluster behind a load balancer scales from three to six web nodes for exam week. Each new node reports "not ready" until its local caches are warm.
- A school on a single VM gets a speed score of 54, follows the four next best actions and reaches 81 without hiring a consultant.
- A hosting team uses the blueprint and bottleneck reports to size a new database server with numbers instead of guesses.

## Screenshots

Command Center with speed score, next best actions and engines:

![Command Center](docs/screenshots/command_center.png)

Topology detection with evidence and manual override:

![Topology selector](docs/screenshots/topology_selector.png)

Exam Shield:

![Exam Shield](docs/screenshots/exam_shield.png)

Bottlenecks by page type and component:

![Bottlenecks](docs/screenshots/bottlenecks.png)

Learned quiet windows:

![Traffic](docs/screenshots/traffic.png)

Server blueprint:

![Server blueprint](docs/screenshots/server_blueprint.png)

## Requirements

- Moodle 5.0, 5.1, 5.2 or 5.3.
- PHP 8.2 or later, as required by your Moodle version.
- PostgreSQL, MariaDB or MySQL.
- Cron running every minute.
- Optional: the GD extension (media optimiser), APCu and Redis (cache router and guardian), igbinary and zstd for Redis serialisation, exif (to keep the orientation of phone photos). Engines whose extension is missing switch themselves off and say so.

No other plugins, external services or JavaScript libraries are needed.

## Installation

1. Copy the plugin to `admin/tool/turbo` in your Moodle code. On Moodle 5.1 and later that is `public/admin/tool/turbo`.
2. Visit *Site administration > Notifications*, or run `php admin/cli/upgrade.php`.
3. Open *Site administration > Server > Turbo Performance Suite > Command Center* and press **Run benchmark**. The result appears within a minute, when cron has run the job.

### Quick start

1. Check the detected topology in the pill next to the title. Change it under *Topology* if detection is wrong.
2. Work through *Next best actions* from the top. Each links to the report or setting that fixes it.
3. Open *Cache stores*, review the plan, press **Apply plan**.
4. Copy the *Server blueprint* snippets that are red into your server configuration and reload PHP.
5. Before your next exam, schedule a window under *Exam Shield*.

### Clusters and containers

Run the warm-up on each node, because node-local caches are per node:

```sh
php admin/tool/turbo/cli/warm_node.php --baseurl=http://127.0.0.1 --quiet
php admin/tool/turbo/cli/warm_node.php --readiness   # exit code 0 = warm, 1 = cold
```

Use `--readiness` as a Kubernetes readiness probe or a load balancer health check. `--baseurl` lets the JavaScript warm-up reach the node directly instead of going through the load balancer.

### Command line

| Script | Purpose |
|---|---|
| `cli/benchmark.php [--store] [--format=json]` | Run the benchmark, optionally store it as a score. |
| `cli/optimize.php --dry-run` | Show what every engine would do. |
| `cli/optimize.php --engines=muc,warm --apply-muc` | Run engines; `--apply-muc` applies the cache plan. |
| `cli/warm_node.php [--stages=theme,js,strings,modinfo]` | Warm this node. |
| `cli/exam_shield.php --enable --courseid=12 --duration=180` | Schedule or arm a window; `--status`, `--disable --id=N`. |

### Settings

Settings live under *Site administration > Server > Turbo Performance Suite*, grouped into General, Front end and profiler, Media, Redis, and Maintenance and Exam Shield. Each group links back to the Command Center. Engines that change content or configuration on their own (automatic cache plan, media optimiser, lazy loading, table rebuilds) are **off by default**.

### Uninstalling

Uninstall from *Site administration > Plugins > Plugins overview*. Before its tables are removed, Turbo undoes every change it still has a record of (cache mappings, store settings, paused tasks, settings) and restores every optimised image from the vault.

## Capabilities

| Capability | Default | Allows |
|---|---|---|
| `tool/turbo:view` | Manager | See the Command Center and reports. |
| `tool/turbo:benchmark` | Admin only | Run benchmarks and audits, profile own requests. |
| `tool/turbo:optimize` | Admin only | Apply and undo optimisations. |
| `tool/turbo:examshield` | Admin only | Schedule, arm and disarm Exam Shield windows. |

All capabilities are system-level. The settings pages need `moodle/site:config` as usual.

## Web services

`tool_turbo_get_status` returns the latest score, the number of queued Turbo jobs, whether Exam Shield is active and whether this node is warm. The Command Center calls it through AJAX to refresh itself when a job finishes. It needs `tool/turbo:view` and a normal login session; there is no external consumer, so the plugin creates no service, user or token.

```json
{"score": 78, "scoretime": 1765478400, "queued": 0, "shieldactive": false, "warm": true}
```

## Logging

Every Turbo action is written to the site logs as an event, so *Site administration > Reports > Logs* answers who changed what and when:

| Event | When |
|---|---|
| Turbo benchmark completed | A benchmark stored a speed score. |
| Turbo change applied / undone | A cache mapping, store setting, paused task or setting was changed or undone. |
| Turbo caches warmed | A warm-up finished on a node. |
| Exam Shield window scheduled / deleted | A window was planned or removed. |
| Exam Shield armed / disarmed | Tasks were paused for an exam, and restored. |
| Turbo image optimised / restored | Logged in the course module the image belongs to, so teachers see it in their course logs. |
| Turbo topology profile changed | The profile was set or returned to automatic. |
| Turbo request profiling switched | An admin started or stopped profiling their own requests. |
| Turbo database maintenance | Statistics were refreshed or tables rebuilt in a quiet window. |
| Turbo old data pruned | Old standard log rows and stale temporary files were deleted. |
| Turbo Command Center / report viewed | An admin opened a Turbo page. |

Changes made by an admin carry their user id. Changes Turbo makes on its own, from cron or the command line, are logged with user 0 and marked as automatic, so the admin account is never credited with what cron did. Events are fired only after a change has been written, so a failed change leaves no log entry.

## Privacy

Turbo stores performance data about the site, not about learners. Page samples contain the page type, timings and memory, never a user id. The admin who applied a change or scheduled an exam window is recorded for the audit trail, and the "profile my requests" preference is stored per admin. Both are covered by the privacy provider: export, and deletion by anonymising the record. The vault keeps the original of an optimised image, including its camera metadata, until the image is deleted.

## Design notes

Some choices differ from what a performance tool might be expected to do. They are deliberate.

- **Images keep their format.** Converting to WebP would rename files and break every link to them in course content. Turbo resizes and recompresses in the same format instead.
- **Protected files are never touched.** Assignment submissions and feedback, quiz and question files, user files, backups and drafts are excluded in code, whatever the settings say.
- **Missing indexes are reported, not created.** Adding an index to a large table can lock it for minutes. The database report lists them; you add them in a maintenance window.
- **Session locks are audited, not changed.** Session handling is core territory. The report shows which settings cause queued requests and what to change.
- **No duplicate cleanup.** Core already cleans logs, task logs, drafts and the trash. Turbo only prunes the standard log when core is set to keep it forever and you set a retention.
- **No heavy work in web requests.** Benchmarks, audits, warm-ups and image work run as cron jobs, pause when load per core or memory is high, and stay out of active Exam Shield windows.
- **The JavaScript warm-up fetches only `$CFG->wwwroot`** or the `--baseurl` given on the command line, never a URL from a form. Sites with a self-signed certificate can set `$CFG->tool_turbo_insecurewarm = true;` in `config.php`.

## Known limitations

- Load per core needs `/proc` or `sys_getloadavg()`; on Windows servers the governor uses memory only.
- The cache router does not create cache stores or store credentials. Create the APCu and Redis stores first.
- Table statistics are read from MySQL, MariaDB and PostgreSQL only.
- Benchmarks measure the node that runs cron. On clusters, run `cli/benchmark.php` on each node to compare them.

## Roadmap

- Report builder data sources for samples and benchmarks.
- Per-course lazy loading overrides.
- Exam Shield integration with the quiz timetable, so windows are suggested from quiz open times.
- A dashboard block with the score for site managers.

## Contributing

Issues and pull requests are welcome. Please run `moodle-plugin-ci` locally (phpcs, phpdoc, mustache, grunt, PHPUnit and Behat) and keep `amd/build` in sync with `grunt amd`.

## License

GNU GPL v3 or later. Copyright 2026 Fliega ([github.com/Fliega](https://github.com/Fliega)).

Use at your own risk.
