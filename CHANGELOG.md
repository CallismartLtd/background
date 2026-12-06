# Changelog

## 1.0.0

First release, extracted from Smart License Server's `SmartLicenseServer\Background`
(job queue, scheduler, worker, runner and heartbeats) into the
`Callismart\Background` namespace.

New compared with the extracted code:

- Storage adapters for Redis, a file and memory, besides the database adapter.
  All four pass one contract test suite, including concurrent workers.
- The database adapter works with any DBPrism database and creates its own
  tables (`create_tables()`, or `DatabaseJobTables` for your migrations).
- The worker builds handlers through a PSR-11 container, a callback, or
  `new $class()`. It can stop cleanly on SIGTERM and SIGINT
  (`handle_signals()`).
- `JobQueue::push()` makes and queues a job in one call. Retries can wait a
  fixed delay or a backoff computed per job.
- The scheduler keeps its state through a `ScheduleStateStoreInterface`
  (file, memory, or callbacks into your own storage) and has no built-in tasks.
- Calendar schedules can run in a time zone, per task or for the whole
  scheduler.
- `BackgroundRunner` takes a `PauseSignalInterface` and an optional worker,
  and its URL throttle is the `min_interval` argument.
- Schedule descriptions, day names and the worker's error format go through
  `Translation::set_translator()`.

Fixes compared with the extracted code:

- A job's result is stored as any JSON value; a scalar result used to read
  back as an empty array.
- `remove_job()` returns false when nothing was removed.
- Claims on databases without row locks (SQLite) check that the job is still
  waiting, so two workers can't take the same job.
- Lock files are no longer deleted after use; deleting them let two runs
  hold "the" lock at once.
- All dates are UTC, whatever the PHP default time zone.
- Listing a job whose class was removed no longer throws; the worker fails
  that job instead.
- "Every 900 seconds" reads "Every 15 minutes".
