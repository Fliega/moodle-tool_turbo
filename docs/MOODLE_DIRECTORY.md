# Listing for the Moodle Marketplace

## Name

Turbo Performance Suite: speed, caching and exam load

## Short summary

Find out why a Moodle site is slow. Admin tool with server benchmark, OPcache and Redis checks, cache warming, image optimisation and preparation for large online exams. For Moodle 5.0 to 5.3.

## Description

`Admin tool [admin/tool/turbo]`

An admin tool that shows why a Moodle site is slow, suggests what to change, and lets you take the change back. It also gets the server ready for a large online exam. You find it under Site administration > Server.

**Highlights**

- **Speed score**: a number from 0 to 100 for caching, server, database, pages and media, with the next steps that help most
- **Benchmark**: how fast disk, database and Redis answer, and whether OPcache has enough memory
- **Slowest pages**: which kinds of pages take the most time, and which plugin or part of Moodle causes it
- **Cache plan**: suggests where each cache should live. Apply it, measure again, and undo it if it does not help
- **Exam Shield**: loads the exam course into the cache before the start and pauses heavy background tasks until the exam is over
- **Quiet hours**: learns when nobody is working and does the housekeeping then
- **Lighter pictures**: scales down large course images and keeps the originals
- **Server settings**: recommended values for PHP, Redis and the database, with the reason for each

*Limits: Needs Moodle 5.0 or later. Changes to php.ini, Redis and the database are only suggested. Deleted log rows cannot be brought back. Not yet tried on a cluster, on MySQL or on Windows.*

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
