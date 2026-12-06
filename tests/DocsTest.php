<?php

/*
 * The documentation's programs run as written (README.md and docs/*.md).
 *
 * A ```php block that starts with `<?php` is a complete program: it runs with the autoloader
 * prepended, for 10 seconds at most, and must exit with status 0. Other php blocks are fragments
 * and are not run. An HTML comment on the line just above a complete program changes that:
 *
 *   <!-- not run: the reason -->   it is not run
 *   <!-- serves 8080 -->           a server: port 8080 becomes a free one, it must answer GET /,
 *                                  then it is stopped
 *   <!-- local http -->            its http:// and https:// URLs go to a local server instead
 *
 *   <!-- runs until stopped -->    it must still run after 2 seconds, with nothing on stderr
 *
 * What a program prints is compared (without trailing whitespace) when the documentation shows it:
 * a fenced block just below an `<!-- output -->` comment after the program, or else the program's
 * `// Outputs: text` comments (`// Outputs after 0.1 s: text` too), in order.
 */

/** @return array<string, array{string, list<string>, ?string}> program, its markers, its output */
function docPrograms(string $root): array
{
    $programs = [];
    foreach (['README.md', ...\array_map(fn ($f) => 'docs/' . \basename($f), \glob("$root/docs/*.md"))] as $file) {
        $lines   = \file("$root/$file", \FILE_IGNORE_NEW_LINES);
        $last    = null;
        for ($i = 0; $i < \count($lines); ++$i) {
            if (!\preg_match('/^```(\w*)/', $lines[$i], $fence)) {
                continue;
            }
            $start = $i;
            $body  = [];
            while (++$i < \count($lines) && '```' !== $lines[$i]) {
                $body[] = $lines[$i];
            }
            $before = $start > 0 ? \trim($lines[$start - 1]) : '';
            if ('<!-- output -->' === $before && null !== $last) {
                $programs[$last][2] = \implode("\n", $body);
            } elseif ('php' === $fence[1] && '<?php' === ($body[0] ?? '')) {
                $last            = "$file:" . ($start + 1);
                \preg_match_all('/<!-- (.+?) -->/', $before, $markers);
                $code            = \implode("\n", $body) . "\n";
                \preg_match_all('~// Outputs(?: [^:]*)?: (.*)$~m', $code, $outputs);
                $programs[$last] = [$code, $markers[1], $outputs[1] ? \implode('', $outputs[1]) : null];
            } elseif ('php' === $fence[1]) {
                $last = null; // a fragment between a program and an output block: not its output
            }
        }
    }

    return $programs;
}

/** A free TCP port on 127.0.0.1. */
function docFreePort(): int
{
    $s    = \stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) \substr(\strrchr(\stream_socket_get_name($s, false), ':'), 1);
    \fclose($s);

    return $port;
}

/** @return array{resource, array<int, resource>} */
function docStart(array $command, string $cwd): array
{
    $process = \proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    \stream_set_blocking($pipes[1], false);
    \stream_set_blocking($pipes[2], false);

    return [$process, $pipes];
}

/**
 * proc_get_status(), with the exit code kept: before PHP 8.3 only the first call that sees the
 * process ended has it, later ones say -1.
 */
function docStatus($process): array
{
    static $exits = [];
    $status       = \proc_get_status($process);
    if (!$status['running']) {
        $status['exitcode'] = $exits[(int) $process] ??= $status['exitcode'];
    }

    return $status;
}

/** Stop it (if it runs) and return [exit status, stdout, stderr]. */
function docStop($process, array $pipes, bool $kill): array
{
    if ($kill) {
        \proc_terminate($process, \SIGKILL);
    }
    $out = $err = '';
    do {
        $status = docStatus($process);
        $out .= \stream_get_contents($pipes[1]);
        $err .= \stream_get_contents($pipes[2]);
        $status['running'] && \usleep(10000);
    } while ($status['running']);
    \proc_close($process);

    return [$status['exitcode'], $out, $err];
}

/** The answer to GET / on $port, or null when nothing answers. */
function docGet(int $port): ?string
{
    \set_error_handler(static fn (): bool => true); // refused until it listens
    try {
        $conn = \stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 1);
    } finally {
        \restore_error_handler();
    }
    if (false === $conn) {
        return null;
    }
    \stream_set_timeout($conn, 5);
    \fwrite($conn, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
    $answer = \stream_get_contents($conn);
    \fclose($conn);

    return '' === $answer ? null : $answer;
}

it('runs the program in the documentation', function (string $code, array $markers, ?string $output) {
    $root = \dirname(__DIR__);
    foreach ($markers as $marker) {
        if (\str_starts_with($marker, 'not run:')) {
            $this->markTestSkipped(\substr($marker, 9));
        }
    }
    $dir = \sys_get_temp_dir() . '/phasync-doc-' . \bin2hex(\random_bytes(4));
    \mkdir($dir);
    \symlink("$root/vendor", "$dir/vendor");
    $php = [\PHP_BINARY, '-d', 'display_errors=stderr', '-d', "auto_prepend_file=$root/vendor/autoload.php"];
    if ($so = \getenv('PHASYNC_EXT_SO')) {
        \array_push($php, '-d', "extension=$so");
    }
    $helpers = [];
    try {
        if (\in_array('local http', $markers, true)) {
            $port = docFreePort();
            \file_put_contents("$dir/router.php", '<?php echo "ok " . $_SERVER["REQUEST_URI"];');
            $helpers[] = docStart([\PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/router.php"], $dir);
            for ($t = \microtime(true); null === docGet($port) && \microtime(true) - $t < 5;) {
                \usleep(20000);
            }
            $code = \preg_replace('~https?://[^/\'"\s]+~', "http://127.0.0.1:$port", $code);
        }
        $serves = \preg_grep('/^serves \d+$/', $markers);
        if ($serves) {
            $port = docFreePort();
            $code = \str_replace(\substr(\reset($serves), 7), (string) $port, $code);
        }
        \file_put_contents("$dir/program.php", $code);
        [$process, $pipes] = docStart([...$php, 'program.php'], $dir);
        $deadline          = \microtime(true) + 10;
        if ($serves) {
            while (null === ($answer = docGet($port)) && \microtime(true) < $deadline && docStatus($process)['running']) {
                \usleep(50000);
            }
            [, $out, $err] = docStop($process, $pipes, true);
            expect($answer)->toStartWith('HTTP/1.', "no answer to GET /\n$out\n$err");
        } elseif (\in_array('runs until stopped', $markers, true)) {
            \usleep(2000000);
            $running             = docStatus($process)['running'];
            [, $out, $err]       = docStop($process, $pipes, true);
            expect($running)->toBeTrue("it ended\n$out\n$err")->and($err)->toBe('');
        } else {
            while (docStatus($process)['running'] && \microtime(true) < $deadline) {
                \usleep(10000);
            }
            $late                  = docStatus($process)['running'];
            [$status, $out, $err]  = docStop($process, $pipes, $late);
            expect($late)->toBeFalse("still running after 10 s\n$out\n$err")
                ->and($status)->toBe(0, "exit status $status\n$out\n$err");
            null === $output || expect(\rtrim($out))->toBe(\rtrim($output));
        }
    } finally {
        foreach ($helpers as [$process, $pipes]) {
            docStop($process, $pipes, true);
        }
        \array_map('unlink', \glob("$dir/*.php"));
        \unlink("$dir/vendor");
        \rmdir($dir);
    }
})->with(docPrograms(\dirname(__DIR__)));
