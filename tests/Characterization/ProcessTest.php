<?php

/*
 * Characterization tests for phasync\Util\Process and ProcessRunner, exercised here through
 * POSIX-only commands (sh, true, printf) (docs/SEMANTICS.md section 14, PRC-1 .. PRC-6). The
 * Windows equivalents live in ProcessWindowsTest.php, since Windows command resolution and
 * signal semantics differ enough that mirroring these one for one, in the same file, would
 * obscure both.
 *
 * These pin how the code behaves TODAY. A failing test means "stop and tell the
 * maintainer" (see tests/Characterization/README.md).
 */

use phasync\Util\Process;
use phasync\Util\ProcessInterface;
use phasync\Util\ProcessRunner;

uses()->group('characterization');

if (\PHP_OS_FAMILY === 'Windows') {
    test('PRC-1: this file exercises only POSIX commands; see ProcessWindowsTest.php')->skip('POSIX only');

    return;
}

/* ------------------------------------------------------------------ PRC-1 */

test('PRC-1: Process::run() returns a ProcessRunner', function () {
    $process = Process::run('true');
    expect($process)->toBeInstanceOf(ProcessRunner::class);
    expect($process)->toBeInstanceOf(ProcessInterface::class);
    expect([ProcessInterface::STDIN, ProcessInterface::STDOUT, ProcessInterface::STDERR])->toBe([0, 1, 2]);
    $process->stop();
});

// PRC-1: Process::run() resolves the executable itself (the way exec() would: a literal path if
// it contains a slash, otherwise a PATH search) and throws before calling proc_open() at all if
// nothing executable is found. This is what makes the failure deterministic: proc_open() performs
// the same resolution, but whether it *reports* a missing executable synchronously depends on the
// platform's glibc version and how PHP was built, which this check does not depend on (see
// src/Process/ProcessRunner.php::resolveCommandPosix).

test('PRC-1: an absolute path that does not exist throws RuntimeException', function () {
    expect(fn () => Process::run('/nonexistent/binary_xyz'))
        ->toThrow(RuntimeException::class, "'/nonexistent/binary_xyz' is not an executable file");
});

test('PRC-1: a relative path resolved against $cwd that does not exist throws RuntimeException', function () {
    expect(fn () => Process::run('./nope', [], \sys_get_temp_dir()))
        ->toThrow(RuntimeException::class, "'./nope' is not an executable file");
});

test('PRC-1: a bare command name not found in PATH throws RuntimeException', function () {
    expect(fn () => Process::run('nonexistent_bare_command_xyz_123'))
        ->toThrow(RuntimeException::class, "'nonexistent_bare_command_xyz_123' was not found in PATH");
});

test('PRC-1: a bare command name found in PATH still runs', function () {
    $process = Process::run('true');
    expect($process)->toBeInstanceOf(ProcessRunner::class);
    $process->stop();
});

test('PRC-1: an existing file without the executable bit throws RuntimeException', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'prc-noexec');
    \file_put_contents($path, "#!/bin/sh\necho hi\n");
    \chmod($path, 0644);
    try {
        expect(fn () => Process::run($path))->toThrow(RuntimeException::class, "'{$path}' is not an executable file");
    } finally {
        \unlink($path);
    }
});

test('PRC-1: an empty PATH makes every bare command throw RuntimeException', function () {
    expect(fn () => Process::run('true', [], null, ['PATH' => '']))
        ->toThrow(RuntimeException::class, "'true' was not found (PATH is empty)");
});

test('PRC-1: a custom PATH is searched instead of the inherited one', function () {
    expect(fn () => Process::run('true', [], null, ['PATH' => \sys_get_temp_dir()]))
        ->toThrow(RuntimeException::class, "'true' was not found in PATH");
    $process = Process::run('true', [], null, ['PATH' => '/usr/bin:/bin']);
    $process->stop();
});

test('PRC-1: a custom environment without a PATH entry is not checked in advance [SURPRISE]', function () {
    // assertExecutable() cannot know the platform's fallback search path for this case, so it
    // deliberately does not throw a possibly wrong "not found". Whatever proc_open() and the
    // platform actually do is what happens; here that still succeeds, because /bin/true also
    // happens to be reachable via the C library's compiled-in default path.
    $process = Process::run('true', [], null, ['FOO' => 'bar']);
    expect($process)->toBeInstanceOf(ProcessRunner::class);
    $process->stop();
})->group('surprise');

/* ------------------------------------------------------------------ PRC-2 */

test('PRC-2: read() returns what the process wrote to STDOUT, inside a coroutine', function () {
    phasync::run(function () {
        $process = Process::run('echo', ['hello world']);
        expect($process->read())->toBe("hello world\n");
    });
});

test('PRC-2: read() works outside a coroutine too', function () {
    $process = Process::run('echo', ['hi']);
    expect($process->read())->toBe("hi\n");
});

test('PRC-2: STDOUT and STDERR are separate streams', function () {
    phasync::run(function () {
        $process = Process::run('sh', ['-c', 'echo out; echo err 1>&2']);
        expect($process->read(ProcessInterface::STDOUT))->toBe("out\n");
        expect($process->read(ProcessInterface::STDERR))->toBe("err\n");
    });
});

test('PRC-2: read() suspends the coroutine, returns what is available, and lets other coroutines run', function () {
    phasync::run(function () {
        $process = Process::run('sh', ['-c', 'echo a; sleep 0.3; echo b']);
        $ticks   = 0;
        $stop    = false;
        $ticker  = phasync::go(function () use (&$ticks, &$stop) {
            while (!$stop) {
                phasync::sleep(0.01);
                ++$ticks;
            }
        });
        expect($process->read())->toBe("a\n");
        expect($process->read())->toBe("b\n");
        $stop = true;
        phasync::await($ticker);
        expect($ticks)->toBeGreaterThan(5);
    });
});

test('PRC-2: arguments are passed as they are, without a shell', function () {
    phasync::run(function () {
        $process = Process::run('printf', ['%s', '$HOME && echo x']);
        expect($process->read())->toBe('$HOME && echo x');
    });
});

test('PRC-2: cwd and env are applied to the child', function () {
    phasync::run(function () {
        $process = Process::run('sh', ['-c', 'echo $PHASYNC_VALUE; pwd'], '/tmp', ['PHASYNC_VALUE' => 'bar', 'PATH' => \getenv('PATH')]);
        // two writes: one read() may return the first alone (it returns what is there), so read to the end
        $output = '';
        while (!\in_array($chunk = $process->read(), ['', false], true)) {
            $output .= $chunk;
        }
        expect($output)->toBe("bar\n/tmp\n");
    });
});

/* ------------------------------------------------------------------ PRC-3 */

test('PRC-3: getExitCode() is false while the process runs, and the exit code afterwards', function () {
    phasync::run(function () {
        $process = Process::run('sh', ['-c', 'sleep 0.2; exit 3']);
        expect($process->isRunning())->toBeTrue();
        expect($process->getExitCode())->toBeFalse();
        expect($process->isStopped())->toBeFalse();

        wait_for_exit($process); // polls: a fixed sleep was too short on a loaded CI runner
        expect($process->isRunning())->toBeFalse();
        expect($process->getExitCode())->toBe(3);
        expect($process->isStopped())->toBeFalse();
    });
});

test('PRC-3: a process that exits normally reports exit code 0', function () {
    phasync::run(function () {
        $process = Process::run('true');
        phasync::sleep(0.2);
        expect($process->getExitCode())->toBe(0);
    });
});

/* ------------------------------------------------------------------ PRC-4 */

test('PRC-4: write() feeds STDIN, and the child answers on STDOUT', function () {
    phasync::run(function () {
        $process = Process::run('cat');
        expect($process->write("ping\n"))->toBe(5);
        expect($process->read())->toBe("ping\n");
        $process->stop();
    });
});

test('PRC-4: closing the STDIN stream makes cat exit with code 0', function () {
    phasync::run(function () {
        $process = Process::run('cat');
        \fclose($process->getStream(ProcessInterface::STDIN));
        wait_for_exit($process); // polls: a fixed sleep was too short on a loaded CI runner
        expect($process->isRunning())->toBeFalse();
        expect($process->getExitCode())->toBe(0);
    });
});

test('PRC-4: getStream() returns the pipe for each standard descriptor and null for anything else', function () {
    $process = Process::run('cat');
    expect(\is_resource($process->getStream(ProcessInterface::STDIN)))->toBeTrue();
    expect(\is_resource($process->getStream(ProcessInterface::STDOUT)))->toBeTrue();
    expect(\is_resource($process->getStream(ProcessInterface::STDERR)))->toBeTrue();
    expect($process->getStream(7))->toBeNull();
    expect(\stream_get_meta_data($process->getStream(ProcessInterface::STDOUT))['blocked'])->toBeFalse();
    $process->stop();
});

/* ------------------------------------------------------------------ PRC-5 */

test('PRC-5: stop() ends a running process with SIGTERM at once, and later calls are harmless', function () {
    phasync::run(function () {
        $process = Process::run('cat');
        $start   = \microtime(true);
        expect($process->stop())->toBeTrue();
        expect(\microtime(true) - $start)->toBeLessThan(1.0);
        expect($process->isRunning())->toBeFalse();
        expect($process->getExitCode())->toBe(-1);

        expect($process->write('x'))->toBeFalse();
        expect($process->sendSignal())->toBeFalse();
        expect($process->stop())->toBeTrue();
    });
});

test('PRC-5: stop() also works outside a coroutine', function () {
    $process = Process::run('cat');
    expect($process->stop())->toBeTrue();
    expect($process->isRunning())->toBeFalse();
});

test('PRC-5: sendSignal() delivers a signal to a running process and reports whether it was sent', function () {
    phasync::run(function () {
        $process = Process::run('sleep', ['5']);
        expect($process->sendSignal(15))->toBeTrue();
        wait_for_exit($process); // polls: a fixed sleep was too short on a loaded CI runner
        expect($process->isRunning())->toBeFalse();
        expect($process->getExitCode())->toBe(-1);
        expect($process->sendSignal(15))->toBeFalse();
    });
});

test('PRC-5: sigstop() pauses the process and sigcont() resumes it, with the platform\'s signal numbers (#96)', function () {
    // SIGSTOP and SIGCONT differ between Linux (19, 18) and macOS/BSD (17, 19): with Linux's
    // numbers hard-coded, sigstop() sent SIGCONT on macOS and sigcont() SIGSTOP.
    phasync::run(function () {
        $process = Process::run('sleep', ['5']);
        expect($process->sigstop())->toBeTrue();
        phasync::sleep(0.2);
        expect($process->isStopped())->toBeTrue();
        expect($process->sigcont())->toBeTrue();
        phasync::sleep(0.2);
        expect($process->isStopped())->toBeFalse();
        expect($process->isRunning())->toBeTrue();
        $process->stop();
    });
});

/* ------------------------------------------------------------------ PRC-6 */

test('PRC-6: output written before the process exited stays readable after the exit was observed', function () {
    // isRunning() and getExitCode() poll the process; seeing it exit closes nothing
    phasync::run(function () {
        $process = Process::run('echo', ['kept output']);
        wait_for_exit($process); // polls: a fixed sleep was too short on a loaded CI runner
        expect($process->isRunning())->toBeFalse();
        expect($process->read())->toBe("kept output\n");
        expect($process->read())->toBe('');
        expect(\is_resource($process->getStream(ProcessInterface::STDOUT)))->toBeTrue();
    });
});
