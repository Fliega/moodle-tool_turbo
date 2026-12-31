# Turbo: reference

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

The [administration guide](admin-guide.md) covers clusters and containers, the command line, logging and design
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
