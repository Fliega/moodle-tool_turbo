<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-dark.svg"><img src="docs/images/hero-light.svg" width="100%" alt="Turbo. One page load with example values: 1,940 ms, of which the database takes 1,203 ms. The benchmark finds that the database answers slowly. After moving often-read data into a cache beside PHP, the page takes 1,150 ms. Keep it, or undo it."></picture>

Everybody has a tip for a slow Moodle: more OPcache, Redis, a bigger server. Which one matters on **yours**? Turbo measures first,
shows where the time goes, and keeps a record of its changes to caches, tasks and settings, so that you can undo them.

On our own test machine, moving caches to APCu brought nothing. Three pages took 242, 168 and 143 ms before, and 273, 196 and
188 ms after, within the usual variation. Database and disk were on the same machine there. A gain can be expected where they are
slow or far away, and only your own measurement will tell.

<p align="center">
<a href="https://github.com/Fliega/moodle-tool_turbo/releases"><img src="docs/images/button-download.svg" width="124" alt="Download"></a>
<a href="docs/reference.md#quick-start"><img src="docs/images/button-start.svg" width="120" alt="Quick start"></a>
<a href="docs/admin-guide.md"><img src="docs/images/button-guide.svg" width="232" alt="Clusters and command line"></a>
</p>

| | What Turbo does |
|---|---|
| **Changes nothing** | benchmark and score, slowest pages, recommended server settings, checks of session locks and missing indexes |
| **Can be undone** | caches moved to APCu, Redis or disk, store settings, tasks paused for an exam, large course images scaled down |
| **Is final** | old log rows deleted, tables rebuilt (both off until you switch them on), statistics of tables refreshed (on) |

<details>
<summary><b>An exam tomorrow at nine</b></summary>

<br>

Schedule a window in *Exam Shield*. It checks the capacity, pauses heavy background tasks, and loads the courses, quiz settings and
questions of the exam into the cache. The tasks return to normal when the window ends.

</details>

<details>
<summary><b>What runs by itself after the installation</b></summary>

<br>

One page view in a hundred is sampled, without a user id. Caches are warmed after a purge. Statistics of tables up to 2 GB
are refreshed in quiet hours. If Redis is nearly full, large caches that can be rebuilt move to disk. The cache plan, the image work, lazy
loading and table rebuilds wait for you. All [settings](docs/reference.md#configuration).

</details>

<details>
<summary><b>With several web servers</b>, tell it so</summary>

<br>

PHP cannot see a load balancer, so a cluster can look like a single server. Set *Load-balanced cluster* under *Topology* before you
apply a cache plan. A Redis on `localhost` would give each server its own version of roles and hidden activities. The
benchmark measures only the server that runs cron.

</details>

**Install:** Moodle **5.0** to 5.3, PHP 8.2 or later. Upload the ZIP under *Site administration > Plugins > Install plugins* (folder
`admin/tool/turbo`, from Moodle 5.1 `public/admin/tool/turbo`), then open *Site administration > Server > Turbo Performance
Suite* and select *Run benchmark*. Cron has to run every minute. Create APCu and Redis stores first if you want to use them.

## Quality

<details>
<summary>Uninstalled after every engine had run: 176 tasks, 577 settings and 61 images as before. Not tried on a cluster, MySQL or Windows.</summary>

<br>

| What | How much (version 1.0.8; the rows marked * were measured with 1.0.6) |
|---|---|
| Unit tests | 138 tests with 723 checks, Moodle 5.3, PostgreSQL and MariaDB |
| Browser tests | 9 scenarios with 122 steps in Chrome on Moodle 5.3; 4 of them in Firefox with version 1.0.7 |
| JavaScript tests | 8 tests in Node.js 22 for the Command Center |
| Content for the right person * | 81 pages compared for 9 people with all caches moved; 92 pages for 4 people with lazy loading |
| Undo * | uninstalling after all engines had run: 176 tasks, 577 settings, all cache mappings and 61 images as before |
| Images * | 60 photos of 1.2 MB in all eight orientations, 47.5 MB saved; an animated image left as it is |
| Failures * | Redis that refuses, hangs or runs out of memory; missing stores; broken folders |
| Update * | from 1.0.5 with changed images, active windows and undo records |

Also not tested: a Redis cluster, and browsers other than Chrome. The [test plan](docs/TEST_PLAN.md) has all cases and the
measured times, so you can repeat them on your own site.

</details>

---

[Reference](docs/reference.md) | [Changes](CHANGELOG.md) | [Help](SUPPORT.md) | [Security](SECURITY.md) | [Contribute](CONTRIBUTING.md) | [GPL v3 or later](LICENSE), by [Fliega](http://fliega.com), no warranty
