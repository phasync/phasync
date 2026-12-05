<?php

/*
 * The characterization tests pin behaviour that depends on process-wide state: the driver
 * singleton (deadline checks, idle timing, GC timing), the default
 * timeout, channel bookkeeping and the GC switch. Older test files also change some of this
 * while they are loaded, so the ambient state depends on load order. Without a reset the
 * results depend on which test ran before, so every characterization test starts from, and
 * leaves behind, the same known state: no leftover coroutines or channel bookkeeping, and a
 * driver that is in the steady state of a loop that is already running (see below).
 *
 * The reset only uses reflection on statics and the driver; nothing under src/ is changed.
 */
if (!\function_exists('phasyncResetProcessState')) {
    function phasyncResetProcessState(): void
    {
        $set = static function (string $class, string $property, mixed $value): void {
            (new ReflectionProperty($class, $property))->setValue(null, $value);
        };

        // Let destructors of objects left over from the previous test run now, not during
        // a later test (a leftover exception holder or channel end would log or throw there).
        \gc_collect_cycles();

        // Leftover queues and flags go with the old driver.
        $set('phasync', 'driver', null);
        $set('phasync\Internal\PromiseHandler', 'handler', null);

        $set('phasync\Internal\Channel', 'blockedCount', 0);

        \gc_enable();

        // Steady state: a driver that has just done its periodic maintenance, so a busy loop's
        // safety net (EventLoop::GC_MAX_INTERVAL) does not fire mid-test. Most pinned behaviour
        // (zero timeouts, cycles surviving unset()) is about a loop that is already running.
        $driver = (new ReflectionMethod('phasync', 'getDriver'))->invoke(null);
        $now    = \microtime(true);
        foreach (['lastGarbageCollect'] as $property) {
            (new ReflectionProperty($driver, $property))->setValue($driver, $now);
        }
        (new ReflectionProperty($driver, 'lastTimeoutSlot'))->setValue($driver, (int) ($now * 100));
    }
}

if (!\function_exists('heldFlagWait')) {
    /**
     * Waits on a flag that this function keeps referenced for the whole wait, so the wait ends
     * only by timeout, cancellation or a raise. Waiting on a flag that nothing else references,
     * `awaitFlag(new stdClass())`, is undefined behaviour (docs/SEMANTICS.md, FLG-1).
     */
    function heldFlagWait(float $timeout = \PHP_FLOAT_MAX): void
    {
        $flag = new stdClass();
        try {
            phasync::awaitFlag($flag, $timeout);
        } finally {
            unset($flag);
        }
    }
}

uses()->beforeEach(function () {
    phasyncResetProcessState();
})->afterEach(function () {
    phasyncResetProcessState();
})->in('Characterization');

// php-http/psr7-integration-tests builds URIs, streams and uploaded files through these PSR-17 factories
\defined('URI_FACTORY') || \define('URI_FACTORY', phasync\Psr\PsrFactory::class);
\defined('STREAM_FACTORY') || \define('STREAM_FACTORY', phasync\Psr\PsrFactory::class);
\defined('UPLOADED_FILE_FACTORY') || \define('UPLOADED_FILE_FACTORY', phasync\Psr\PsrFactory::class);

/**
 * Wait until $process has exited, polling, for at most $timeout seconds. Tests check the exit
 * after this rather than after a fixed sleep, which a loaded CI runner can outlast.
 */
function wait_for_exit(phasync\Util\ProcessInterface $process, float $timeout = 10.0): void
{
    $deadline = \microtime(true) + $timeout;
    while ($process->isRunning() && \microtime(true) < $deadline) {
        phasync::sleep(0.02);
    }
}
