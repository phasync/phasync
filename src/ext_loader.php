<?php

/*
 * Loader for the phasync extension that ships in the release packages under ext/.
 *
 * A C extension cannot load itself from inside its own not-yet-loaded code, so activation is
 * done here, in plain PHP, by re-executing the current CLI process with the extension loaded
 * the normal way (`-d extension=...`). Call phasync\ext\ensure_loaded() once, as early as
 * possible, before any work with side effects (it may replace the process). It does nothing
 * when the extension is already loaded (`extension=` in php.ini, or a previous re-exec).
 */

declare(strict_types=1);

namespace phasync\ext;

if (!\function_exists('phasync\\ext\\current_fiber')) {
    /**
     * The running Fiber.
     *
     * @deprecated since 2.0.5, removed in 2.1: use Fiber::getCurrent(). Kept for released packages
     *             that call it (swerve 0.1, swerve-laravel 0.1).
     */
    function current_fiber(): ?\Fiber
    {
        return \Fiber::getCurrent();
    }
}

/**
 * Ensure the phasync extension is loaded, re-executing this CLI process with
 * `-d extension=<matching .so>` if it is not: with pcntl_exec(), else FFI's execv(), else (as on
 * the official Docker images, which have neither) by running the script again as a child process
 * on the same stdio and exiting with its exit status. Call it first thing in the script.
 *
 * @param string|null $soPath Explicit path to the .so to load. When null,
 *                            the path is taken from the PHASYNC_EXT_SO environment variable, else the
 *                            per-ABI file under the package's ext/ directory.
 *
 * @throws \RuntimeException if the extension is absent and cannot be loaded
 *                           (no re-exec primitive, wrong SAPI, no matching binary, or the re-exec
 *                           ran but the extension still did not load)
 *
 * @topic blocking-calls-and-the-extension
 *
 * @example examples/ensure_loaded/1-load-or-run-without.php Load the extension, or run without it
 */
function ensure_loaded(?string $soPath = null): void
{
    if (\extension_loaded('phasync')) {
        _check_version();

        return;   // already active (PIE, extension= / a prior re-exec)
    }
    if (\PHP_VERSION_ID < 80300) {
        throw new \RuntimeException(_needs_php83());
    }

    // Loop guard: if we already re-execed and the extension still is not
    // here, the .so is missing or ABI-mismatched — do not re-exec again.
    if ('1' === \getenv('PHASYNC_EXT_REEXEC')) {
        throw new \RuntimeException('phasync\\ext\\ensure_loaded(): re-exec did not load the phasync extension. The selected binary is missing or does not match this PHP build (' . _abi_key() . ').');
    }

    // Non-CLI SAPIs (php-fpm, apache2handler/mod_php, cgi, …) cannot be
    // re-executed to load an extension mid-request. There the extension must
    // be loaded the normal way, so require it in php.ini and fail loudly.
    if (\PHP_SAPI !== 'cli' && \PHP_SAPI !== 'phpdbg') {
        throw new \RuntimeException('phasync\\ext\\ensure_loaded(): the phasync extension is not loaded and cannot be auto-loaded on the "' . \PHP_SAPI . '" SAPI. Load it via php.ini for this SAPI, e.g. add "extension=phasync" (point extension_dir at, or give an absolute path to, the matching binary for ' . _abi_key() . ').');
    }

    $so = $soPath ?? _resolve_so();
    if (null === $so || !\is_file($so)) {
        throw new \RuntimeException('phasync\\ext\\ensure_loaded(): no phasync binary found for this platform (' . _abi_key() . ").\n" . 'Release packages bundle binaries in ext/; a dev checkout has none. ' . "Set PHASYNC_EXT_SO to a matching binary or add 'extension=<path>' to php.ini. " . 'Report a missing platform at https://github.com/phasync/phasync/issues.');
    }

    // Rebuild the exact command line (preserving the user's own -d flags etc.)
    // and insert our extension flag right after the interpreter.
    $args  = _original_args();                 // interpreter args + script + argv
    $extra = ['-d', 'extension=' . $so];
    \putenv('PHASYNC_EXT_REEXEC=1');          // inherited by the re-exec'd child

    if (\function_exists('pcntl_exec')) {
        // pcntl_exec sets argv[0] = PHP_BINARY itself.
        \pcntl_exec(\PHP_BINARY, \array_merge($extra, $args));
        // only reached if exec failed
    }

    if (\class_exists(\FFI::class) && _ffi_execv(\array_merge([\PHP_BINARY], $extra, $args))) {
        // _ffi_execv does not return on success
    }

    // Neither (the official Docker images have no pcntl and no FFI): the script runs again in a
    // child PHP with the extension, on this process's stdio, and this one ends with its exit status
    $proc = \function_exists('proc_open') ? @\proc_open(\array_merge([\PHP_BINARY], $extra, $args), [\STDIN, \STDOUT, \STDERR], $pipes) : false;
    if (false !== $proc) {
        exit(\proc_close($proc));
    }

    throw new \RuntimeException('phasync\\ext\\ensure_loaded(): cannot re-exec to load the extension (neither pcntl_exec(), FFI execv() nor proc_open() is available). Run with "php -d extension=' . $so . ' …" instead.');
}

/**
 * The extension versions this phasync works with: the same major.minor version, from this one on.
 * Patch versions are independent.
 *
 * @internal
 */
const MIN_EXT_VERSION = '2.1.0';

/**
 * Throws when the loaded extension is a version this phasync does not work with: an extension
 * installed with PIE is updated apart from phasync, which composer updates.
 *
 * @internal
 *
 * @throws \RuntimeException naming both versions and what to update
 */
function _check_version(): void
{
    if (null !== $problem = _version_problem((string) \phpversion('phasync'))) {
        throw new \RuntimeException($problem);
    }
}

/**
 * What is wrong with extension version $version for this phasync, or null when nothing is.
 *
 * @internal
 */
function _version_problem(string $version): ?string
{
    [$major, $minor] = \explode('.', MIN_EXT_VERSION);
    $series          = "$major.$minor";
    if (\version_compare($version, $major . '.' . ($minor + 1) . '.0-dev', '>=')) {
        return "The loaded phasync extension is version $version, newer than this phasync works with ($series.x). Update phasync (composer update phasync/phasync), or install ext-phasync $series.x.";
    }
    if (\version_compare($version, MIN_EXT_VERSION, '<')) {
        return "The loaded phasync extension is version $version; this phasync needs $series.x from " . MIN_EXT_VERSION . ' on. Update it (pie install phasync/ext-phasync), or remove it from php.ini to use the binary that comes with phasync (vendor/bin/phasync).';
    }

    return null;
}

/**
 * Why there is no extension on this PHP.
 *
 * @internal
 */
function _needs_php83(): string
{
    return 'The phasync extension needs PHP 8.3 or later; this is PHP ' . \PHP_VERSION . '. phasync itself runs on this PHP without it.';
}

/**
 * ABI key for this PHP build, e.g. "8.5-nts-x86_64-glibc" or "8.5-nts-arm64-darwin".
 *
 * @internal
 */
function _abi_key(): string
{
    return \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION
        . '-' . (\PHP_ZTS ? 'zts' : 'nts')
        . '-' . \php_uname('m')
        . '-' . ('Darwin' === \PHP_OS_FAMILY ? 'darwin' : (\glob('/lib/ld-musl-*.so.1') ? 'musl' : 'glibc'));
}

/**
 * Resolve the .so to load: env override, then the per-ABI file in ext/.
 *
 * @internal
 */
function _resolve_so(): ?string
{
    $env = \getenv('PHASYNC_EXT_SO');
    if (\is_string($env) && '' !== $env) {
        return $env;
    }
    $so = \dirname(__DIR__) . '/ext/phasync-' . _abi_key() . '.so';

    return \is_file($so) ? $so : null;
}

/**
 * The real interpreter argv (including flags the user passed before the
 * script), minus argv[0]. Uses /proc/self/cmdline where available so that
 * flags like -d memory_limit=… survive the re-exec; falls back to the script
 * argv (which drops interpreter flags).
 *
 * @internal
 *
 * @return list<string>
 */
function _original_args(): array
{
    $raw = @\file_get_contents('/proc/self/cmdline');
    if (false !== $raw && '' !== $raw) {
        $parts = \explode("\0", \rtrim($raw, "\0"));
        \array_shift($parts);   // drop argv[0] (the interpreter)

        return $parts;
    }

    // Fallback: script + its args (interpreter flags are not recoverable here).
    return $_SERVER['argv'] ?? [];
}

/**
 * Replace the current process via libc execv() through FFI. Returns false if
 * FFI is unusable; does not return on success.
 *
 * @internal
 *
 * @param list<string> $argv full argv including argv[0]
 */
function _ffi_execv(array $argv): bool
{
    try {
        $ffi = \FFI::cdef('int execv(const char *path, char *const argv[]);');
    } catch (\Throwable) {
        return false;   // ffi.enable=0, or cdef blocked
    }
    $n = \count($argv);
    // owned=false: we are about to replace the image, so nothing needs freeing.
    $c    = $ffi->new('char*[' . ($n + 1) . ']', false);
    $keep = [];
    foreach ($argv as $i => $s) {
        $buf = $ffi->new('char[' . (\strlen($s) + 1) . ']', false);
        \FFI::memcpy($buf, $s, \strlen($s));
        $buf[\strlen($s)] = "\0";
        $c[$i]            = $ffi->cast('char *', $buf);
        $keep[]           = $buf;
    }
    $c[$n] = null;
    $ffi->execv(\PHP_BINARY, $c);

    return false;   // execv returned -> it failed
}
