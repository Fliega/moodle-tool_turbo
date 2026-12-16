<!-- Copyright 2026 Fliega (https://github.com/Fliega). GNU GPL v3 or later. -->
# Changes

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
