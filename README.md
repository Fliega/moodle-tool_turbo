# Turbo Performance Suite for Moodle

An administration tool that measures the performance of a Moodle site, recommends and applies cache and media
optimisations, and prepares the server for large online exams.

[![CI](https://github.com/Fliega/moodle-tool_turbo/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Fliega/moodle-tool_turbo/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/Fliega/moodle-tool_turbo?include_prereleases&label=release)](https://github.com/Fliega/moodle-tool_turbo/releases)
![Moodle 5.0 to 5.3](https://img.shields.io/badge/Moodle-5.0%20to%205.3-f98012)
[![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

[Features](#features) · [Compatibility](#compatibility) · [Installation](#installation) ·
[Administration guide](docs/admin-guide.md) · [Changelog](CHANGELOG.md) · [Support](SUPPORT.md)

![Command Center with speed score, score breakdown, next best actions and engines](docs/screenshots/command_center.png)

## Overview

Slow Moodle sites usually have several causes: OPcache is too small, caches are stored on a network share, Redis evicts
sessions under load, a backup task starts during an exam, or course pages deliver full-size photos. The individual
measures are documented, but it is difficult to find out which of them matter on a particular server.

Turbo Performance Suite detects how the site is deployed, measures it, and shows a score and a prioritised list of
actions. Changes to cache mappings, cache stores, tasks and settings are recorded and can be undone, and the original of
every optimised image is kept. Before an exam, Exam Shield checks the capacity, pauses heavy background tasks and loads
the exam courses into the cache. The tool is intended for administrators of busy sites at universities, schools and
companies.

## Features

### Measurement and reports

- **Command Center:** score out of 100 for caching, runtime, database, front end and media, with history, next actions,
  engine status and recent changes
- **Topology detection:** five deployment profiles (shared hosting, all-in-one server, external database, load-balanced
  cluster, containers) with evidence and manual selection
- **Benchmark:** disk and dataroot access, database and Redis latency, CPU, OPcache hit rate, sampled server time
- **Bottleneck profiler:** slowest page types and components from a sample of page views, by 95th percentile, database
  time and memory
- **Server blueprint:** recommended `php.ini`, `redis.conf` and database settings, sized from the measured memory
- **Session lock audit:** session handler and lock settings that delay parallel requests

### Caching

- **Cache warmer:** rebuilds theme CSS, JavaScript, language strings and course caches after a purge or deployment, in
  batches that pause under load, with a readiness check for load balancers and containers
- **Cache store router:** plans which cache definitions belong in APCu, Redis or on disk, and applies the plan on request
- **Redis guardian:** watches memory and evictions and moves large rebuildable caches to disk under pressure; it can
  restore them later and switch stores to igbinary and zstd

### Exams

- **Exam Shield:** scheduled windows with a capacity check, paused background tasks and preloaded exam courses, quiz
  settings and questions. Tasks return to normal when the window ends, or the last one if windows overlap

### Media, front end and database

- **Media optimiser:** scales down oversized course images and removes camera metadata. File names, formats and links stay
  the same
- **Front-end accelerator:** lazy loading for images and embeds on course pages, and preconnect hints for configured hosts
- **Database tuner:** check for missing indexes, table sizes, statistics refresh and optional table rebuilds
- **Traffic learner:** derives quiet hours from 30 days of activity, so that maintenance runs at times of low use

## Screenshots

The images show the interface with invented data.

**Exam Shield with capacity check and scheduled windows**

![Exam Shield page with capacity check and exam windows](docs/screenshots/exam_shield.png)

| Topology detection | Bottlenecks |
| --- | --- |
| ![Topology selector with evidence and manual selection](docs/screenshots/topology_selector.png) | ![Bottlenecks by page type and component](docs/screenshots/bottlenecks.png) |

| Learned quiet windows | Server blueprint |
| --- | --- |
| ![Traffic by weekday and hour with quiet windows](docs/screenshots/traffic.png) | ![Recommended server settings](docs/screenshots/server_blueprint.png) |

## Compatibility

| | |
| --- | --- |
| Component | `tool_turbo` |
| Install path | `admin/tool/turbo` |
| Moodle | 5.0 to 5.3 LTS |
| PHP | 8.2 or later, as required by the Moodle release |
| Databases | PostgreSQL and MariaDB (tested), MySQL |
| Release | 1.0.6 (stable) |
| Dependencies | None. No external services or JavaScript libraries are needed. |

Optional PHP extensions: GD (media optimiser), exif (orientation of photos), APCu and Redis (cache router and Redis
guardian), igbinary and zstd (Redis serialisation). Engines whose extension is missing switch themselves off and report
it.

## Quality

Version 1.0.6, 26 December 2026:

| What | How much |
| --- | --- |
| Unit tests | 126 tests with 624 checks on Moodle 5.3 with PostgreSQL and MariaDB |
| Browser tests | 4 scenarios with 45 steps, in Chrome |
| Content for the right person | 81 pages compared for 9 people with all caches moved; 92 pages compared for 4 people with lazy loading |
| Undo | Uninstalling after all engines had run: 176 tasks, 577 settings, all cache mappings and 61 images as before |
| Images | 60 photos of 1.2 MB in all eight orientations, 47.5 MB saved; an animated image left as it is |
| Failures | Redis that refuses, hangs or runs out of memory; missing stores; broken folders |
| Update | From 1.0.5 with changed images, active windows and undo records |

On the test machine, moving caches to APCu gave no measurable gain: the median for a page was 242, 168 and 143 ms before and 273, 196
and 188 ms after, within the usual variation. The database and the disk were on the same machine there. A gain can be expected
where they are slow or remote, so measure on your own site.

Not tested: a Redis cluster, several web servers, MySQL, Windows servers, and other browsers than Chrome. These figures do not replace a trial on
your own site. The [test plan](docs/TEST_PLAN.md) has all cases, the test data and the measured times.

## Installation

1. Download the ZIP file from the [releases page](https://github.com/Fliega/moodle-tool_turbo/releases) and upload it under
   *Site administration > Plugins > Install plugins*. Alternatively, copy the plugin to `admin/tool/turbo`
   (`public/admin/tool/turbo` in Moodle 5.1 and later).
2. Open *Site administration > Notifications*, or run `php admin/cli/upgrade.php`.
3. Make sure that cron runs every minute.
4. Open *Site administration > Server > Turbo Performance Suite > Command Center* and select *Run benchmark*. The result
   appears after cron has run the job.

When the plugin is uninstalled, it undoes the changes it still has a record of (cache mappings, store settings, paused
tasks, settings) and restores the optimised images.

## Configuration

*Site administration > Server > Turbo Performance Suite*

| Setting | Default | Purpose |
| --- | --- | --- |
| Topology profile | Detect automatically | Deployment profile used by all engines |
| Warm caches automatically | On | Warm-up after a purge or a theme change |
| Apply the cache store plan automatically | Off | Lets `cli/optimize.php` apply the plan without `--apply-muc`; no scheduled task does this |
| Pause background work above | 0.8 load per core | Turbo tasks pause above this load |
| Quiet windows | Learned from traffic | Learned or fixed hours for maintenance |
| Lazy load images and embeds | Off | Quiz attempts, login and administration pages are never changed |
| Enable sampling | On, 1 % of page views | Data for the bottleneck profiler |
| Optimise course images | Off | Media optimiser |
| Guard Redis memory | On, threshold 85 % | Moves the listed caches to disk under memory pressure |
| Refresh statistics in quiet windows | On | Runs `ANALYZE` on tables up to 2 GB |
| Rebuild bloated tables | Off | Runs `OPTIMIZE TABLE` or `VACUUM` in quiet windows |
| Turbo log retention | Off | Deletes old rows of the standard log if Moodle keeps them forever |

The [administration guide](docs/admin-guide.md) covers clusters and containers, the command line, logging and design
decisions.

## Quick start

1. Check the detected topology next to the title of the Command Center, and change it under *Topology* if it is wrong.
2. Work through *Next best actions* from the top. Each entry links to the report or setting concerned.
3. Open *Cache stores*, review the plan and select *Apply plan*. A cache that you have already put into a store of the right kind
   stays there.
4. Transfer the relevant settings of the *Server blueprint* to the server configuration and reload PHP.
5. Schedule a window under *Exam Shield* before the next exam.

## Capabilities

| Capability | Default roles | Purpose |
| --- | --- | --- |
| `tool/turbo:view` | Manager | Command Center and reports |
| `tool/turbo:benchmark` | None | Run benchmarks and audits, profile own requests |
| `tool/turbo:optimize` | None | Apply and undo optimisations |
| `tool/turbo:examshield` | None | Schedule, arm and disarm Exam Shield windows |

All capabilities apply to the system context. Those without a default role are available to site administrators only. The
settings pages need `moodle/site:config`.

## Web services

| Function | Purpose |
| --- | --- |
| `tool_turbo_get_status` | AJAX function for the Command Center: latest score, queued jobs, state of Exam Shield and the cache of the node. Needs `tool/turbo:view` |

## Security and privacy

- Page samples contain the page type, timings and memory, never a user id.
- The user who applied a change or scheduled a window is recorded, and the preference for profiling own requests is stored
  per user. The Privacy API is implemented for export and for deletion by anonymising the record.
- The original of an optimised image, including its camera metadata, is kept until the image is deleted.
- All actions are written to the Moodle log as events.
- Submissions, feedback, quiz and question files, user files, backups and drafts are excluded from the media optimiser in
  the code and cannot be added in the settings.

## Known limitations

- Log rows deleted by *Turbo log retention* cannot be restored, and table rebuilds and refreshed statistics cannot be
  undone.
- The load per core needs `/proc` or `sys_getloadavg()`. On Windows servers, only memory is considered.
- PHP cannot see a load balancer. A cluster without a network file system for dataroot and without Redis sessions looks like a
  single server. Before the plan uses a Redis on localhost, the page asks to check the topology; with several web servers,
  set it to *Load-balanced cluster* yourself.
- The cache router does not create cache stores or store credentials. Create the APCu and Redis stores first.
- Table statistics are read from MySQL, MariaDB and PostgreSQL only.
- Benchmarks measure the node that runs cron. On clusters, run `cli/benchmark.php` on each node to compare them.
- Missing indexes are reported but not created. Images are not converted to other formats.

## Roadmap

- Report builder data sources for samples and benchmarks
- Lazy loading settings per course
- Suggested Exam Shield windows based on the opening times of quizzes
- Dashboard block with the score for site managers

## Support and contributing

- Questions, bug reports and feature requests: [SUPPORT.md](SUPPORT.md)
- Security problems: [SECURITY.md](SECURITY.md)
- Development and pull requests: [CONTRIBUTING.md](CONTRIBUTING.md)
- Version history: [CHANGELOG.md](CHANGELOG.md)

## License

Copyright 2026 [Fliega](https://github.com/Fliega). Licensed under the [GNU General Public License v3 or later](LICENSE).
Provided without warranty; use at your own risk.
