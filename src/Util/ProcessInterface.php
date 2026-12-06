<?php

namespace phasync\Util;

/**
 * A child process started with `Process::run()`, with its standard streams usable from coroutines.
 *
 * `read()` and `write()` wait for their stream without blocking the other coroutines. When `isRunning()` or another status call notices that the process has ended, its standard input closes; what it wrote to its output stays readable with `read()`, then `''` (on Windows, output not read before it exited is lost: SEMANTICS PRC-6).
 *
 * ```php
 * phasync::run(function () {
 *     $cat = phasync\Util\Process::run('cat');
 *     $cat->write("ping\n");
 *     echo $cat->read();            // ping
 *     $cat->stop();
 * });
 * ```
 *
 * @see phasync\Util\Process::run
 *
 * @topic processes
 *
 * @example examples/ProcessInterface/1-talk-to-a-child.php Talk to a child process
 */
interface ProcessInterface
{
    public const STDIN  = 0;
    public const STDOUT = 1;
    public const STDERR = 2;

    /**
     * Ends the process: SIGTERM, then SIGKILL after one second, and waits up to five seconds in all.
     *
     * @return bool true if the process is no longer running
     *
     * @see ProcessInterface::sendSignal
     *
     * @example examples/ProcessInterface.stop/1-end-a-long-runner.php End a process that runs too long
     */
    public function stop(): bool;

    /**
     * Returns true if the process is running.
     *
     * @see ProcessInterface::getExitCode
     */
    public function isRunning(): bool;

    /**
     * Returns true if the process is paused by a stop signal.
     *
     * Always false on Windows.
     *
     * @see ProcessInterface::isRunning
     */
    public function isStopped(): bool;

    /**
     * Returns the exit code of the process, or false while it runs.
     *
     * @return int|false false if the process is still running
     *
     * @see ProcessInterface::isRunning
     */
    public function getExitCode(): int|false;

    /**
     * Sends a signal to the process, and returns false without sending it if the process is not running.
     *
     * On Windows the signal cannot be chosen: every call ends the process at once.
     *
     * @param int $signal the signal number; 15 is SIGTERM
     *
     * @return bool true if the signal was sent
     *
     * @see ProcessInterface::stop
     *
     * @example examples/ProcessInterface.sendSignal/1-sigterm.php A child that cleans up on SIGTERM
     */
    public function sendSignal(int $signal = 15): bool;

    /**
     * Waits until the stream has something to read, and returns what is there.
     *
     * What the process wrote in several writes may come in several reads: to get all of it, read until the empty string,
     * which is the end of the stream. What the process wrote before it ended stays readable after it ended, except on
     * Windows, where output not read before the process exited may be lost: read while it runs.
     *
     * @param int $fd `ProcessInterface::STDOUT` or `STDERR`
     *
     * @throws \phasync\IOException if the stream is closed
     *
     * @return string|false what was read
     *
     * @see ProcessInterface::write
     *
     * @example examples/ProcessInterface.read/1-stdout-and-stderr.php Read standard output and standard error
     */
    public function read(int $fd = self::STDOUT): string|false;

    /**
     * Waits until the stream can take data, and writes as much as it takes.
     *
     * @param string $data what to write
     * @param int    $fd   `ProcessInterface::STDIN`
     *
     * @throws \phasync\IOException if the stream is closed
     *
     * @return int|false the number of bytes written, which may be less than all of `$data`; false if the process is not running
     *
     * @see ProcessInterface::read
     *
     * @example examples/ProcessInterface.write/1-feed-stdin.php Feed standard input, then close it
     */
    public function write(string $data, int $fd = self::STDIN): int|false;

    /**
     * Returns the stream of a standard descriptor, for `stream_select()`, `phasync::readable()` and the like.
     *
     * @param int $fd `ProcessInterface::STDIN`, `STDOUT` or `STDERR`
     *
     * @return resource|null null for any other number
     *
     * @example examples/ProcessInterface.getStream/1-wait-for-output.php Wait for output with a timeout
     */
    public function getStream(int $fd): mixed;
}
