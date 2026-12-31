# Listing for the Moodle Marketplace

## Name

Turbo Performance Suite: speed, caching and exam load

## Short summary

Find out why a Moodle site is slow. Admin tool with server benchmark, OPcache and Redis checks, cache warming, image optimisation and preparation for large online exams. For Moodle 5.0 to 5.3.

## Description

I moved the caches of my test machine to APCu, because everybody recommends it. Three pages had taken 242, 168 and 143 milliseconds. Afterwards they took 273, 196 and 188. It had brought nothing: database and disk were on the same machine and fast enough already.

On your server the same step may help a lot, for example if the database is on another machine. You only know when you measure. That is what Turbo is for. It is an admin tool for people who look after a Moodle site. It shows where the time goes, suggests what to change, and remembers its changes to caches, tasks and settings so that you can take them back.

**Monday: "Moodle is slow"**

Open Site administration > Server > Turbo Performance Suite and press "Run benchmark". Cron does the work, and soon you have the response times of disk, database and Redis, the state of OPcache, and a score from 0 to 100. The score matters less than the list below it, "Next best actions", which starts with the most urgent one.

Look at the slowest page types too. If only one kind of page is slow, a new server will not help you much.

Then change one thing and measure again. If the plan for the caches does not help, undo it.

**Thursday: an exam with several hundred people**

In "Exam Shield" you enter the exam course and a time window. When the window opens, Turbo checks the free capacity, loads the course, the quiz settings and the questions into the cache, and pauses heavy tasks such as automatic backups, search indexing and statistics. When the window ends, these tasks run as before. You can change the list.

This does not turn a small server into a big one. It keeps the server from doing its housekeeping while everybody presses "Start attempt".

**What does it do without asking me?**

Four things start with the installation:

- It measures one page view in a hundred, without a user id.
- It warms the caches after they were purged.
- It refreshes the statistics of database tables up to 2 GB in quiet hours.
- It watches Redis and moves large caches to disk when the memory is nearly full.

Each has its own switch. Moving caches by plan, scaling down course images, lazy loading, rebuilding tables and deleting old log rows wait until you turn them on.

**What cannot be undone**

Deleted log rows are gone. Rebuilt tables and refreshed statistics cannot be put back either, but they do not change any content. For scaled images the originals are kept.

**Several web servers?**

Then set "Topology" to a load-balanced cluster yourself, before you apply anything. PHP cannot see a load balancer. Otherwise the plan could choose a Redis on localhost, and each server would have its own idea of who may see what. The benchmark describes only the server on which cron runs. I have not tried Turbo on a real cluster, on MySQL or on Windows.

**Before the first benchmark**

Cron has to run every minute, and Moodle has to be 5.0 or newer. Turbo works without any other plugin. APCu and Redis are optional; create their cache stores in Moodle first, because Turbo does not do that. For the images PHP needs the extension GD.

Recommendations for php.ini, Redis and the database are only shown. Somebody with access to the server has to enter them.

Managers can read the reports. Benchmarks, changes and exam windows are for site administrators until you give these rights to somebody else. Teachers and students never see the tool.

**What it records about people**

Who applied a change and who planned an exam window. The Privacy API exports this and makes it anonymous on request. Pictures in submissions, quizzes and user files are never touched. The tool does not contact any service on the internet.

## Pictures

The first picture is the header drawing of the README as a still PNG. The others are screenshots of a running Moodle, in this order:

1. Turbo. One page load with example values: 1,940 ms, of which the database takes 1,203 ms. The benchmark finds that the database answers slowly. After moving often-read data into a cache beside PHP, the page takes 1,150 ms. Keep it, or undo it.
2. Start page of Turbo with a speed score of 87 out of 100, the points for caching, runtime, database, front end and media, three suggested next steps, and the state of the seven parts of the tool.
3. Report of the slowest page types in a week. Each row shows the number of samples, the average time, the database reads and the memory. A list on the right shows which component uses most of the time.
4. Table of PHP settings with the current value, the recommended value and the reason. Values that are too low, such as 128 for the OPcache memory, are red.
5. Exam Shield page with the free capacity of the server, the tasks that pause during an exam, and a form that plans a two-hour window for the course Introduction to statistics on 7 January.
6. Heat map of the week with one cell per hour. Weekday mornings and afternoons are dark because they are busy, and the hours after midnight are framed in green as the quiet window.

## Tags

performance, slow Moodle, cache, Redis, OPcache, benchmark, image optimisation, online exams

## Links

- Source code: https://github.com/Fliega/moodle-tool_turbo
- Documentation: https://github.com/Fliega/moodle-tool_turbo#readme
- Issue tracker: https://github.com/Fliega/moodle-tool_turbo/issues
