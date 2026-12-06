# Changelog

Releases before 2.0.0 are listed on the GitHub releases page.

## Unreleased

- Tests: PRC-2's "cwd and env are applied to the child" reads to the end of the output: its child writes two lines in two writes, and one `read()` returns what is there, which on a busy machine was the first line alone (a CI flake on PHP 8.6). `ProcessInterface::read()`'s docblock says so, and no longer says the stream closes when the process ends (it stays readable since the PRC-6 fix), except on Windows, where unread output may be lost when the process exits. The Windows PRC-6 test pinned it as always lost; it is a race, and CI saw it kept: the test accepts either.
- Docs: every complete program in `README.md` and `docs/*.md` runs in CI (`tests/DocsTest.php`; the conventions are in CONTRIBUTING.md). The `phasync::writable()` example in docs/async-io-basics.md waited on `php://temp` and failed with `Stream closed`; it uses a socket pair now. The RateLimiter example runs for 2 seconds, not 10.
- `Process`: output a process wrote before it exited is no longer lost once `isRunning()` or `getExitCode()` has seen it exit: only its standard input closes then; the output pipes stay open until the `ProcessRunner` goes, so `read()` returns it, then `''` (SEMANTICS PRC-6, was a known defect). A child that exited before the first `read()` made that `read()` throw `IOException`, a flaky CI failure.
- On Windows, a process started with an environment of its own (`Process::run(..., $env)`) that had no `SYSTEMROOT` exited at once without output (PHP does): the parent's `SYSTEMROOT` is now added, as Go's os/exec does. CI's Windows job runs every process test again; it had stopped at an earlier warning and hidden this.
- `phasync\ext\ensure_loaded()` works without pcntl and FFI (the official Docker images have neither): it runs the script again as a child PHP with the extension, on the same stdin, stdout and stderr, and exits with its exit status, as `vendor/bin/phasync` already did. It threw "cannot re-exec ... neither pcntl_exec() nor FFI execv() is available".
- README: `pie install phasync/ext-phasync` needs `unzip` (or ext-zip) to open the 2.1.0 binaries; without it PIE 1.6 builds from source. A dead link to swerve's benchmark records is gone.
- README: Install comes first, with one table for how the extension gets loaded. ProcessInterface's docs say the output stays readable after the exit. Tests: SCO-7 and the process tests no longer depend on timing.

## 2.1.0 (2026-11-29)

Requires ext-phasync 2.1.0 (`MIN_EXT_VERSION`), which is the event-loop core only. `sapi()`,
`run_next()`, `dup2()`, `include_global()` and the memo, stat cache and gc-grace features moved to
the new ext-swerve (`Swerve\ext\*`, used by phasync/swerve); the `run`/`begin`/`finish` keywords
and the `phasync.keywords` ini setting are gone. `vendor/bin/phasync` no longer turns keywords on.
`composer.json` suggests ext-phasync. `tests/ServiceStartTest.php` moved to phasync/swerve.

- PHP 8.6: `Synchronized::run()` with an object token no longer calls `spl_object_hash()`, which PHP 8.6 deprecates. CI covers 8.6.
- Release tags carry ext-phasync's binaries for PHP 8.3 to 8.6, NTS and ZTS (48). ext-phasync crashed at startup on every ZTS PHP before 2.1.0; from PHP 8.6, Docker's official `php:8.6-cli` image is ZTS.

## 2.0.11 (2026-11-16)

Bundles ext-phasync 2.0.9 (with ext-scope 0.6.1), and requires it: `MIN_EXT_VERSION` is 2.0.9.

- ext-phasync 2.0.9: a request's ini changes (`ini_set()`, `set_include_path()`, `error_reporting()`, ...) under `sapi()` are undone once no request is running, as php-fpm undoes them at each request's end; what ran before the first request set stays. Requests that overlap share ini values meanwhile.
- ext-scope 0.6.1: `unset()` of a request superglobal inside a `Scope`, with `$_REQUEST` also set, hung the process on PHP 8.2 to 8.4.
- A coroutine that code of its own suspends with `Fiber::suspend()`, waiting for nothing phasync knows of, goes on in the next tick, as from `phasync::yield()`; its `Fiber::suspend()` returns null. It was never resumed: a swerve request into Drupal 11 hung, since Drupal's entity storage, renderer and menu code suspend the current Fiber when there is one, for whoever runs it to resume it at once (#164). phasync's own waits suspend with the loop, which tells them apart; a wait registered through the loop's internals is resumed by that wait.

## 2.0.10 (2026-11-08)

Bundles ext-phasync 2.0.8.

- `$_SESSION` was lost after a wait in a request that runs under ext-phasync's `sapi()` inside a `Scope` other than the root, as every swerve request does: `isset($_SESSION)` turned false, and reading a key written before the wait crashed the process. ext-scope's session isolation and `sapi()`'s own session handling both swapped the session on each fiber switch, the second with stale state; inside a non-root Scope, `sapi()` now leaves the session to ext-scope (phasync/ext-phasync#22, swerve#108).

## 2.0.9 (2026-11-04)

Bundles ext-phasync 2.0.7 (with ext-scope 0.6.0) and requires fiber-interop/scope ^0.6: the Scope package and extension now share a version number, so 2.0.9 is the first release where "scope 0.6" means both.

- A wait that ended before its timeout, because a flag was raised, a slot unparked or the coroutine woken, left the timeout behind when it was shorter than 10 ms and no longer one was pending. The stale timeout made that coroutine's next short wait fail with `LogicException: The Fiber is already scheduled`, or expired a later wait early with a `TimeoutException`. Several coroutines waiting for the same stream, each with a short timeout, hit both; `fiber\await()` on one task from several awaiters did too (fiber-interop/api's stress tier: `ReadinessTest::testReadersContendingOnOneStream` and `OrderingTest::testRepeatableAwaitUnderContention`).

## 2.0.8 (2026-11-04)

Bundles ext-phasync 2.0.7 (with ext-scope 0.6.0), requires fiber-interop/scope ^0.5, as 2.0.7 did.

- `Request::getUri()` and `ServerRequest::getUri()` read an absolute-form request target (`http://example.com/x`) as the URI, an authority-form one (CONNECT) as its authority, and `*` as an empty path, as RFC 9112 section 3.3 has it. With a Host header they returned `http://example.comhttp://example.com/x`.

## 2.0.7 (2026-10-30)

Bundles ext-phasync 2.0.7, with ext-scope 0.6.0, and requires fiber-interop/scope 0.5 (Scope RFC 0.10: a fiber runs in the scope current where it is started). Everything in 2.0.7-RC1 below, and:

- `phasync::service()` no longer runs the service up to its first wait: the event loop starts it in its next turn, and `service()` returns first. A coroutine belongs to the request (ext-phasync's `sapi()`) of the code that starts it, so a service started inline by the first request that needed it, such as a publisher's forwarder or the `MySQLiAwaiter` and `CurlAwaiter` pollers, kept that request's state alive for as long as it ran. A service cancelled before its first turn starts all the same and gets the cancellation where it first waits, so its own `finally` blocks run; so does an `onScopeChange()` hook's exception thrown as the loop starts it. `MySQLiAwaiter` frees its connection right through such a start (#137).
- Correction to 2.0.7-RC1: Scope-bound coroutines do not leave the request that started them. ext-phasync 2.0.7 reverts that change: Scope gives hosts no introspection beyond the RFC. Code that serves many requests is started outside them; `service()` now is.
- Needs ext-phasync 2.0.7 or a later 2.0.x when the extension is loaded.

## 2.0.7-RC1 (2026-10-29)

Bundles ext-phasync 2.0.7-RC1: Scope-bound coroutines leave the request that started them, one reader per stream and one coroutine at a time per PDO, mysqli or phpredis connection, writers queue on a stream, persistent connections refused unless `phasync.allow_persistent=1`, and select() up to 4096 watched descriptors before epoll.

- A channel's creator may wait on it like any coroutine: the 100 ms "likely deadlock" guess and its `ChannelException` are gone, and so is the busy `yield()` loop behind it. A wait nothing can ever end fails the outermost `run()` with a `DeadlockException`, exactly, when the last coroutine that could have ended it is done. `activate()` does nothing and is deprecated, removed in 2.1; on a subscriber it no longer throws. (#153)
- `phasync::await()` of a promise sleeps until it settles instead of yielding in a loop; a promise nothing can settle any more fails `run()` with a `DeadlockException`. (#152)
- Channel `read()` and `write()` no longer start with a `phasync::sleep()`: one that need not wait returns at once, without letting other coroutines run first (SEMANTICS CHN-10). An unbuffered `write()` still waiting when the reading end is closed or dropped throws `ChannelException('Channel is closed')`; the value was never read. (#158)
- `BufferedStream` and `UnbufferedStream` wait until the other side acts by default, instead of throwing a "possible deadlock" `TimeoutException` after 60 seconds; a stall nothing can end is an exact `DeadlockException`. `$deadlockTimeout` remains for a timeout of your own. The coroutine that created an `UnbufferedStream` may convert it to a string. (#158)
- `ResourceStream::__toString()` leaves the waiting to `read()`: no `yield()` between reads. (#154)
- A long ready queue no longer makes timers late: a tick resumes ready coroutines until the next timer is due or 10 ms have passed (1 ms at least), leaves the rest queued in order, and the timers due then run before them. A timer is late by about one coroutine's turn instead of a whole queue's (100 coroutines with 1 ms of work each: 184 ms late before, under 2 ms now). Also after a preemption with ext-phasync.
- A coroutine's scope, and what only it holds, is freed as the coroutine ends, also when nothing else runs: when the loop has nothing to run it switches to the scope `run()` began in, instead of keeping the last coroutine's scope live until another coroutine runs. A request's resources in an idle worker were held until its next event. (#159)
- The loop collects cyclic garbage at every idle moment (nothing runnable, and a `poll(0)` finds no ready I/O), then waits for what remains of its timeout. Idle collections are paced by their own cost: the next waits 20 times the last one's duration (under 5 % of the time), so a big application's heap isn't collected at each short wait of a request, such as every database round trip. It collected at most once per 0.5 s, and up to 4 s apart after collections that found little: an idle worker kept garbage that held a resource, such as a connection in a reference cycle, for that long. `PHASYNC_GC_MIN_INTERVAL` is gone; a loop that never idles still collects every 0.5 s (`GC_MAX_INTERVAL`), and no longer backs off. Within 30 s of a second with nothing to run, a busy loop waits up to 15 s for an idle moment instead: a site's bursts (a page and its assets) collect in the quiet after them. A destructor that runs in the collection and wakes a coroutine wakes it at once. (#160)
- Several coroutines may wait to write one stream (`phasync::writable()`, a log written by many): they queue, and each time the stream is writable the one that waited longest goes on. A second reader still gets `LogicException`. (#161)
- `Frame` is `Countable`: `count(phasync::frame())` is how many coroutines belong to the frame now, the one running it included. A server tells by it whether a request left coroutines running.
- Needs ext-phasync 2.0.7 or later 2.0.x when the extension is loaded: an older one installed with PIE or in php.ini was used in place of the bundled binary, without the fixes above. (#162)
- CI runs the suite on a thread-safe PHP 8.5 with ext-parallel: each thread runs a phasync loop of its own; `docs/use-in-existing-projects.md` tells how to wait for a thread without blocking the loop. (#145, #149)

## 2.0.6 (2026-10-28)

Bundles ext-phasync 2.0.5, with ext-scope 0.5.0: cheaper scope switches, and a per-tick poll as cheap as 2.0.3's.

- With ext-scope 0.5 (bundled in ext-phasync), the loop runs its ticks in a scope of its own through `Scope::__run_without()` (coroutines still run in the scope they were started in): resuming coroutines of one scope switches no state, and moving between two scopes switches once instead of twice. `onScopeChange()` hooks no longer see a switch back to the caller's scope between coroutines.
- `StringBuffer::read()` and `readFixed()` are 30-50% faster: only a read that waits claims the single reader slot, and the deadline is computed only then; 2.0.5 claimed it for every read (15-24% slower than 2.0.4).
- `StringBuffer` keeps written chunks as they are and reads them with `substr()`; a read that spans chunks is assembled with one `implode()`. `readFixed()` of a 4 MB frame from 4 KB writes takes 6 ms (2.0.5: 906 ms, 2.0.4: 10 ms), and 16 MB written at once and read in 4 KB pieces takes 16 ms (2.0.4: 9.8 s). Small reads from a long chunk split its unread rest into pieces aligned to the read size once more than `BUFFER_WASTE_THRESHOLD` (64 KB) is read; `BUFFER_WASTE_LIMIT` is its deprecated alias, removed in 2.1. `unread()` of the bytes just read steps back instead of queueing a copy. Frame benchmarks 8-30% faster than 2.0.4.
- With ext-phasync, the loop resumes and cancels every coroutine with `Fiber::resume()`/`throw()`, including one a blocking call suspended: no lookup per resume (buffered channels 10%, socket round trips 8% faster).

## 2.0.5 (2026-10-27)

Bundles ext-phasync 2.0.4, with ext-scope 0.4.4. With the extension, coroutines wait through its
`Suspension`; `run`, `begin` and `finish` become keywords for `phasync::run()`, `go()` and
`await()` under `vendor/bin/phasync`; `sapi()` runs PHP's own request startup, so php.ini's limits
and `filter_input()` apply per request; memcached and redis session locks wait in the coroutine;
and `session_start()` throws instead of blocking when another scope of the process holds that
session's lock.

Requires fiber-interop/scope 0.4. A new `Scope` starts with empty `$_GET`, `$_POST`, `$_COOKIE`,
`$_FILES`, `$_REQUEST` and `$_SERVER`, PHP's ini timezone and locale, and no session; whoever
creates it seeds what it needs. Coroutines still share their creator's scope. `Scope::bind()`
wraps a callback to run in a given scope.

- `phasync::cancel()` on a coroutine that already ended does nothing, as documented; it threw `InvalidArgumentException`.
- A second coroutine reading a `StringBuffer` while another is reading throws `LogicException`; the reads interleaved.
- `awaitFlag()` and `park()` timeouts under 10 ms fire at their real time, not in 10 ms steps.
- `RateLimiter` documents its token-bucket contract.
- `ResourceStream::getSize()` is null for a stream with no size (a socket, a pipe, php://input), and casting such a stream to string reads it; it reported 0, with a warning for php://input, and the cast returned ''.
- Reading a large `StringBuffer` chunk in pieces takes linear time; every read copied the unread rest (16 MB in 64 KB reads: 1.2 s, now 2 ms). `BUFFER_WASTE_LIMIT` is unused and deprecated.
- Needs ext-phasync 2.0.4 or later 2.0.x when the extension is loaded: the extension's minor version must match phasync's. With it, a blocking call suspends its coroutine through the extension's `Suspension`, and a wait in a Fiber the coroutine runs itself (Drupal's renderer) suspends the whole coroutine instead of running the loop in place. A coroutine busy in such a Fiber is preempted too.
- phasync replaces `phasync/fiber-interop-facade`.
- `phasync\ext\current_fiber()` is deprecated: use `Fiber::getCurrent()`.

## 2.0.4 (2026-10-20)

Bundles ext-phasync 2.0.2, with ext-scope 0.3.1: loading the extension no longer slows code
that doesn't use it. Generators now switch scope through calls compiled into their own bodies,
so ordinary function calls cost what they cost without the extension (they were 15-20% slower).

## 2.0.3 (2026-10-19)

Bundles ext-phasync 2.0.1: the Linux glibc binaries need at most glibc 2.34, so they load on
Debian 12, Ubuntu 22.04 and RHEL 9; `curl_exec()` in a coroutine resumes after
`curl_pause(CURLPAUSE_CONT)`.

## 2.0.2 (2026-10-19)

Documentation corrections.

## 2.0.1 (2026-10-19)

phasync no longer declares fiber-interop's exception interfaces; the fiber-interop phasync
adapter translates phasync's exceptions, as adapters do for every runtime. This also lets
phasync load alongside TrueAsync, whose `Async\` namespace collides with the old `async\`.

## 2.0.0 (2026-10-19)

Coroutines on stock PHP Fibers. Release packages carry prebuilt binaries of the optional
phasync extension, ext-phasync 2.0.0 (also `pie install phasync/ext-phasync`), with the
`Scope` class from `fiber-interop/ext-scope` bundled inside it. Upgrading from 1.x:
[UPGRADING.md](UPGRADING.md).
