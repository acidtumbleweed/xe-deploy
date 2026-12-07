<?php

namespace XeDeploy;

/**
 * Running programs: always an argument list (never a shell string), in an environment without this app's own
 * PHPXE_* variables (so an app started from here doesn't think it's xe-developer), with ~/.local/bin, Composer's
 * global bin and the per-user toolchains that exist (Rust's ~/.cargo/bin or $CARGO_HOME/bin, Go's ~/go/bin, Deno, Bun)
 * on the PATH: a window started from the desktop's menu has the session's short PATH, without what ~/.bashrc or
 * ~/.profile add, so `cargo` wasn't found there although it worked in a terminal.
 */
final class Proc
{
    /** @return array<string, string> */
    public static function Env(array $extra = []): array
    {
        $env = [];
        foreach (getenv() as $k => $v)
            if (!str_starts_with((string)$k, 'PHPXE_'))
                $env[$k] = $v;
        $home = rtrim((string)($env['HOME'] ?? getenv('HOME')), '/');
        $path = array_filter(explode(':', (string)($env['PATH'] ?? '/usr/local/bin:/usr/bin:/bin')));
        $extraDirs = $home === '' ? [] : ["$home/.local/bin", "$home/.config/composer/vendor/bin", "$home/.composer/vendor/bin"];
        $tools = [];
        if (($cargo = rtrim((string)($env['CARGO_HOME'] ?? ''), '/')) !== '')
            $tools[] = "$cargo/bin";
        if ($home !== '')
            array_push($tools, "$home/.cargo/bin", "$home/go/bin", "$home/.deno/bin", "$home/.bun/bin");
        foreach ($tools as $dir)
            if (is_dir($dir))
                $extraDirs[] = $dir;
        foreach ([...$extraDirs, '/usr/local/bin', '/usr/bin', '/bin'] as $dir)
            if (!in_array($dir, $path, true))
                $path[] = $dir;
        $env['PATH'] = implode(':', $path);
        // Inside a built xe-developer, the launcher set these for the bundled PHP: your shells and builds get your own.
        if (($rt = self::BundledRuntime()) !== null)
        {
            if (($env['PHP_INI_SCAN_DIR'] ?? null) === '')
                unset($env['PHP_INI_SCAN_DIR']);
            if (isset($env['LD_LIBRARY_PATH']))
            {
                $libs = array_filter(explode(':', $env['LD_LIBRARY_PATH']), fn($d) => $d !== '' && !str_starts_with($d, "$rt/"));
                if ($libs)
                    $env['LD_LIBRARY_PATH'] = implode(':', $libs);
                else
                    unset($env['LD_LIBRARY_PATH']);
            }
        }
        $env['COMPOSER_NO_INTERACTION'] = '1';
        $env['NO_COLOR'] = '1';
        return array_merge($env, $extra);
    }

    /** The runtime folder when this PHP is one bundled inside a built app (bin/php next to runtime.json), else null. */
    public static function BundledRuntime(): ?string
    {
        $rt = dirname(PHP_BINARY, 2);
        return is_file("$rt/runtime.json") ? $rt : null;
    }

    /**
     * How to start this same PHP for our own scripts (bin/job.php, bin/term.php, bin/fetch-php.php): a bundled one
     * needs its php.ini, extension folder and libraries (what the launcher gives it), which Env() leaves out.
     */
    public static function PhpArgv(): array
    {
        $rt = self::BundledRuntime();
        if ($rt === null)
            return [PHP_BINARY];
        $argv = ['env', 'PHP_INI_SCAN_DIR='];
        if (is_dir("$rt/lib"))
            $argv[] = "LD_LIBRARY_PATH=$rt/lib";
        $argv[] = PHP_BINARY;
        return is_file("$rt/php.ini")
            ? [...$argv, '-c', "$rt/php.ini", '-d', "extension_dir=$rt/ext"]
            : [...$argv, '-n'];
    }

    /**
     * How to run one of our own PHP scripts with $args. A built xe-deploy keeps its code in a phar (build.protect
     * pack), and PHP can't start a phar:// path as its script, so that one is require'd from -r ($argv as usual).
     */
    public static function Script(string $file, string ...$args): array
    {
        if (!str_starts_with($file, 'phar://'))
            return [...self::PhpArgv(), $file, ...$args];
        return [...self::PhpArgv(), '-r', '$argv = array_slice($argv, 1); $_SERVER["argv"] = $argv; require $argv[0];', '--', $file, ...$args];
    }

    /** The php for building your apps: the one on your PATH, else this one. */
    public static function AppPhp(): array
    {
        $php = self::Which('php');
        return $php !== null ? [$php] : self::PhpArgv();
    }

    /**
     * The full path of a program on the PATH above (or $path), or null. Programs are started by this full path:
     * proc_open looks a bare name up on xe-deploy's own PATH, not the one it hands the program.
     */
    public static function Which(string $name, ?string $path = null): ?string
    {
        if (str_contains($name, '/'))
            return is_file($name) && is_executable($name) ? $name : null;
        foreach (explode(':', $path ?? self::Env()['PATH']) as $dir)
            if ($dir !== '' && is_file("$dir/$name") && is_executable("$dir/$name"))
                return "$dir/$name";
        return null;
    }

    /**
     * Runs a program and waits (at most $timeout seconds, then it's stopped).
     * @param list<string> $argv
     * @return array{code: int, out: string, timedOut: bool}
     */
    public static function Run(array $argv, ?string $cwd = null, int $timeout = 60, array $env = [], ?string $input = null): array
    {
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        $vars = self::Env($env);
        if ($argv !== [] && ($full = self::Which((string)$argv[0], $vars['PATH'])) !== null)
            $argv[0] = $full;
        $p = @proc_open($argv, $spec, $pipes, $cwd, $vars);
        if (!is_resource($p))
            return ['code' => 127, 'out' => "Couldn't start {$argv[0]}.", 'timedOut' => false];
        if ($input !== null)
            fwrite($pipes[0], $input);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        $out = '';
        $end = microtime(true) + $timeout;
        $timedOut = false;
        while (true)
        {
            $read = [$pipes[1]];
            $w = $e = null;
            if (@stream_select($read, $w, $e, 0, 200000))
            {
                $chunk = fread($pipes[1], 65536);
                if ($chunk !== false)
                    $out .= $chunk;
            }
            if (feof($pipes[1]))
                break;
            if (microtime(true) > $end)
            {
                $timedOut = true;
                proc_terminate($p);
                break;
            }
        }
        fclose($pipes[1]);
        $code = proc_close($p);
        if ($timedOut)
            $out .= "\n(stopped after {$timeout} s)";
        return ['code' => $timedOut ? 124 : $code, 'out' => self::Plain($out), 'timedOut' => $timedOut];
    }

    /** Output without terminal colours and carriage-return redraws. */
    public static function Plain(string $s): string
    {
        $s = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]|\x1B\][^\x07]*\x07/', '', $s) ?? $s;
        // A line redrawn with \r (a progress bar): keep what it says last.
        return preg_replace('/[^\n]*\r(?!\n)/', '', $s) ?? $s;
    }

    /** "vendor/bin/phpxe build pages --x=1" → an argument list (quotes respected; no shell features). */
    public static function Split(string $command): array
    {
        preg_match_all('/"((?:\\\\.|[^"\\\\])*)"|\'([^\']*)\'|(\S+)/', $command, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $part)
            $out[] = isset($part[3]) && $part[3] !== '' ? $part[3] : (($part[2] ?? '') !== '' ? $part[2] : stripcslashes($part[1]));
        return $out;
    }
}
