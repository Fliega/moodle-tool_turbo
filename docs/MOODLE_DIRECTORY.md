# Listing for the Moodle plugins directory

## Name

Turbo Performance Suite: speed, caching and exam load

## Short summary

Find out why a Moodle site is slow. Admin tool with server benchmark, OPcache and Redis checks, cache warming, image optimisation and preparation for large online exams. For Moodle 5.0 to 5.3.

## Description

A slow site can have many causes: too little OPcache memory, caches on a network drive, a full Redis server, photos of 8 MB on a course page, or a backup job that starts in the middle of an exam. Advice for each of them is easy to find. Knowing which one applies to your server is harder.

This tool measures the server, gives it a score from 0 to 100 and lists the next steps in order of priority. You then decide which of them to apply.

### Measuring first

- A benchmark of disk, data directory, database and Redis response times, and processor
- Page types and components that take the most time, taken from a sample of 1 % of page views
- A map of busy and quiet hours, learned from the activity of the last 30 days
- Suggested values for PHP, Redis and the database, based on the memory of the machine
- A check of the session settings that make parallel requests wait

The tool recognises single servers, clusters, containers and small shared hosting, and adapts its advice. You can correct the detected type.

### Applying changes

- Warm the caches after a purge or an update, so that the first visitors do not have to wait
- Assign caches to APCu, Redis or disk according to a plan you can read beforehand
- Scale down oversized JPEG and PNG images in course content; names and links stay the same, and the originals are kept
- Load images and embedded content on course pages only when they come into view

Changes to caches, tasks and settings are recorded and can be undone in the Command Center. Images can be restored.

### Before a large exam

Exam Shield works with time windows. You choose the exam courses and the time. The tool checks the free capacity, pauses heavy background tasks and loads the courses and quizzes into the cache. When the window ends, the tasks run again.

### Active after installation

Four functions start without further action: sampling page views, warming caches after a purge, watching Redis memory, and refreshing database statistics in quiet hours. If Redis is under memory pressure, selected caches are moved to disk. Each function has its own switch. The cache plan, image optimisation, lazy loading, table rebuilds and deletion of old log rows stay off until you enable them.

### Permissions

By default, managers can look at the Command Center and the reports. Benchmarks, changes and Exam Shield are reserved for site administrators until you give the capabilities `tool/turbo:benchmark`, `tool/turbo:optimize` and `tool/turbo:examshield` to a role. Teachers and students see nothing of the tool.

### Personal data

Page samples contain the page type, timings and memory use, but no user id. The plugin stores who applied a change or planned an exam window, and implements the Privacy API for export and anonymisation. It contacts no external service. Submissions, feedback files, quiz files and user files are never touched by the image optimisation. Originals of course photos keep their camera data until the image is deleted.

### Starting out

1. Install the plugin and make sure that cron runs every minute.
2. Open Site administration > Server > Turbo Performance Suite > Command Center and select Run benchmark.
3. Compare the detected server type with your real setup.
4. Work through Next best actions from the top and run the benchmark again afterwards.

Changes to the PHP or Redis configuration are only suggested. Somebody with access to the server has to make them.

### What it cannot do

- How much faster a site becomes depends on the server. An overloaded machine still needs more resources.
- Deleted log rows, rebuilt tables and refreshed statistics cannot be undone.
- APCu and Redis stores must be created in Moodle first. Image optimisation needs the PHP extension GD.
- Missing database indexes are reported, but you have to create them yourself.
- On a cluster, the benchmark describes only the node that runs it. A command line script is available for the others.
- On Windows servers, the processor load is not measured.

## Tags

performance, slow Moodle, cache, Redis, OPcache, benchmark, image optimisation, online exams

## Links

- Source code: https://github.com/Fliega/moodle-tool_turbo
- Documentation: https://github.com/Fliega/moodle-tool_turbo#readme
- Issue tracker: https://github.com/Fliega/moodle-tool_turbo/issues
