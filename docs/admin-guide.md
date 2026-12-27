# Administration guide

## Clusters and containers

Node-local caches exist once per node, so run the warm-up on each node:

```sh
php admin/tool/turbo/cli/warm_node.php --baseurl=http://127.0.0.1 --quiet
php admin/tool/turbo/cli/warm_node.php --readiness   # exit code 0 = warm, 1 = cold
```

Use `--readiness` as a Kubernetes readiness probe or as the health check of a load balancer, so that a node receives
traffic only when its caches are warm. With `--baseurl`, the JavaScript warm-up reaches the node directly instead of going
through the load balancer.

The warm-up fetches only `$CFG->wwwroot` or the address given with `--baseurl`, never an address from a form. Sites with a
self-signed certificate can set `$CFG->tool_turbo_insecurewarm = true;` in `config.php`. This switches the certificate
check of the warm-up off.

## Command line

In Moodle 5.1 and later, the scripts are in `public/admin/tool/turbo/cli`.

| Script | Purpose |
| --- | --- |
| `cli/benchmark.php [--store] [--format=json]` | Run the benchmark, optionally store it as a score |
| `cli/optimize.php --dry-run` | Show what every engine would do |
| `cli/optimize.php --dry-run --profile=cluster_lb` | The same for another topology; the stored one stays |
| `cli/optimize.php --engines=muc,warm --apply-muc` | Run engines; `--apply-muc` applies the cache plan |
| `cli/warm_node.php [--stages=theme,js,strings,modinfo]` | Warm this node |
| `cli/exam_shield.php --enable --courseid=12 --duration=180` | Schedule or arm a window; also `--status` and `--disable --id=N` |

## Cache plan

Shared caches such as roles, course structure and completion must be the same on every web server. On a cluster or with
containers, the plan therefore leaves out Redis stores on `localhost`, `127.0.0.1` or a socket and says so. The profile is
detected from the file system of dataroot, the session handler and the database host. Turbo cannot see other web servers. If the
detected profile is wrong, set it under *Topology* before the plan is applied.

A cache with an explicit mapping to a store of the right kind keeps it, also when it has several stores. When a store was deleted
after a change, *Undo* uses the remaining ones, or the default store, and names the missing one.

The option *Apply the cache store plan automatically* only concerns `cli/optimize.php`. No scheduled task applies the plan.

## Settings

The settings are grouped into General, Front end and profiler, Media, Redis, and Maintenance and Exam Shield. Engines that
change content or configuration on their own (automatic cache plan, media optimiser, lazy loading, table rebuilds) are off
by default. The Redis guardian is on by default. It moves the caches listed under *Caches that may leave Redis* to disk
when memory use exceeds the threshold.

## Web service response

`tool_turbo_get_status` is called by the Command Center to refresh itself when a job has finished. It needs
`tool/turbo:view` and a login session. The plugin creates no external service, user or token.

```json
{"score": 78, "scoretime": 1765478400, "queued": 0, "shieldactive": false, "warm": true}
```

## Logging

Every action is written to the site logs as an event, so *Site administration > Reports > Logs* shows who changed what and
when.

| Event | When |
| --- | --- |
| Turbo benchmark completed | A benchmark stored a speed score |
| Turbo change applied / undone | A cache mapping, store setting, paused task or setting was changed or undone |
| Turbo caches warmed | A warm-up finished on a node |
| Exam Shield window scheduled / deleted | A window was planned or removed |
| Exam Shield armed / disarmed | Tasks were paused for an exam, and restored |
| Turbo image optimised / restored | Logged in the course module the image belongs to, so teachers see it in their course logs |
| Turbo topology profile changed | The profile was set or returned to automatic |
| Turbo request profiling switched | An administrator started or stopped profiling their own requests |
| Turbo database maintenance | Statistics were refreshed or tables rebuilt in a quiet window |
| Turbo old data pruned | Old standard log rows and stale temporary files were deleted |
| Turbo Command Center / report viewed | An administrator opened a Turbo page |

Changes made by an administrator carry their user id. Changes made from cron or the command line are logged with user 0 and
marked as automatic. Events are written only after a change has been saved, so a failed change leaves no log entry.

## Design decisions

- **Images keep their format.** Converting to WebP would rename files and break links to them in course content. Images are
  resized and recompressed in the same format.
- **Protected files are never touched.** Assignment submissions and feedback, quiz and question files, user files, backups
  and drafts are excluded in the code, whatever the settings say.
- **Missing indexes are reported, not created.** Adding an index to a large table can lock it for minutes. The database
  report lists them; add them in a maintenance window.
- **Session locks are audited, not changed.** The report shows which settings cause queued requests and what to change.
- **No duplicate cleanup.** Moodle already cleans logs, task logs, drafts and the trash. The plugin prunes the standard log
  only when Moodle is set to keep it forever and a retention period is configured.
- **No heavy work in web requests.** Benchmarks, audits, warm-ups and image work run as cron jobs, pause when the load per
  core or the memory use is high, and stay out of active Exam Shield windows.
