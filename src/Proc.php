<?php

namespace XeDeploy;

use Phpxe\Desktop\Desktop;
use Phpxe\Desktop\DesktopException;
use Phpxe\Desktop\Places;

/**
 * Running programs: always an argument list (never a shell string), in an environment without this app's own
 * PHPXE_* variables (so an app started from here doesn't think it's xe-developer), with ~/.local/bin, Composer's
 * global bin and the per-user toolchains that exist (Rust's ~/.cargo/bin or $CARGO_HOME/bin, Go's ~/go/bin, Deno, Bun)
 * on the PATH: a window started from the desktop's menu has the session's short PATH, without what ~/.bashrc or
 * ~/.profile add, so `cargo` wasn't found there although it worked in a terminal. On Windows the same toolchain
 * folders under the profile, phpxe-desktop's bin folder and %APPDATA%\Composer\vendor\bin.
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
        $windows = Places::IsWindows();
        // Windows spells it Path: keep the name it has (two spellings in one environment would fight).
        $pathKey = 'PATH';
        if ($windows)
            foreach (array_keys($env) as $k)
                if (strcasecmp((string)$k, 'PATH') === 0)
                    $pathKey = (string)$k;
        $home = Places::Home();
        $path = array_filter(explode(PATH_SEPARATOR, (string)($env[$pathKey] ?? ($windows ? '' : '/usr/local/bin:/usr/bin:/bin'))));
        $sep = Places::Sep();
        if ($windows)
            $extraDirs = [Places::BinDir(), rtrim((string)getenv('APPDATA'), '\\/') . '\\Composer\\vendor\\bin'];
        else
            $extraDirs = $home === '' ? [] : ["$home/.local/bin", "$home/.config/composer/vendor/bin", "$home/.composer/vendor/bin"];
        $tools = [];
        if (($cargo = rtrim((string)($env['CARGO_HOME'] ?? ''), '/\\')) !== '')
            $tools[] = "$cargo{$sep}bin";
        if ($home !== '')
            array_push($tools, "$home$sep.cargo{$sep}bin", "{$home}{$sep}go{$sep}bin", "$home$sep.deno{$sep}bin", "$home$sep.bun{$sep}bin");
        foreach ($tools as $dir)
            if (is_dir($dir))
                $extraDirs[] = $dir;
        if (!$windows)
            array_push($extraDirs, '/usr/local/bin', '/usr/bin', '/bin');
        foreach ($extraDirs as $dir)
            if (!in_array($dir, $path, true))
                $path[] = $dir;
        // A Windows install has no php on the PATH (the installer registers a runtime instead): what a project's
        // commands call as `php` (composer test, Composer's .bat proxies) is the registered PHP, else this app's own.
        if ($windows && self::Which('php', implode(PATH_SEPARATOR, $path)) === null)
            $path[] = dirname(self::RegisteredPhp() ?? PHP_BINARY);
        $env[$pathKey] = implode(PATH_SEPARATOR, $path);
        // Inside a built xe-deploy, the launcher set these for the bundled PHP: your shells and builds get your own.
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

    /** The PATH of an environment from Env() (whatever Windows calls the variable). */
    public static function Path(array $env): string
    {
        foreach ($env as $k => $v)
            if (strcasecmp((string)$k, 'PATH') === 0)
                return (string)$v;
        return '';
    }

    /** The runtime folder when this PHP is one bundled inside a built app (bin/php next to runtime.json), else null. */
    public static function BundledRuntime(): ?string
    {
        $rt = dirname(PHP_BINARY, 2);
        return is_file("$rt/runtime.json") ? $rt : null;
    }

    /**
     * How to start this same PHP for our own scripts (bin/job.php, bin/batch.php): a bundled one needs its php.ini,
     * extension folder and libraries (what the launcher gives it), which Env() leaves out.
     */
    public static function PhpArgv(): array
    {
        $rt = self::BundledRuntime();
        if ($rt === null)
            return [PHP_BINARY];
        // Windows has no env command (and its PHP looks in no scan folder of its own): the options below are enough.
        $argv = Places::IsWindows() ? [] : ['env', 'PHP_INI_SCAN_DIR='];
        if (!Places::IsWindows() && is_dir("$rt/lib"))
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
     * The full path of a program on the PATH above (or $path; on Windows also as .exe, .cmd or .bat), or null.
     * Programs are started by this full path: proc_open looks a bare name up on xe-deploy's own PATH, not the one it
     * hands the program.
     */
    /** The PHP phpxe-desktop's runtimes.json names as default (what the Windows installer registers), if it's there. */
    public static function RegisteredPhp(): ?string
    {
        foreach ([Places::ToolConfig(), Places::SystemConfig()] as $dir)
        {
            $c = json_decode((string)@file_get_contents($dir . Places::Sep() . 'runtimes.json'), true);
            $php = is_array($c) && is_string($c['default'] ?? null) ? (string)(($c['runtimes'][$c['default']] ?? [])['php'] ?? '') : '';
            $php = Projects::Plain($php);
            if ($php !== '' && is_file($php))
                return $php;
        }
        return null;
    }

    public static function Which(string $name, ?string $path = null): ?string
    {
        if (str_contains($name, '/') || str_contains($name, '\\'))
            return Places::Runs($name) ? $name : null;
        $names = Places::IsWindows() && !preg_match('~\.(exe|cmd|bat)$~i', $name) ? ["$name.exe", "$name.cmd", "$name.bat"] : [$name];
        foreach (explode(PATH_SEPARATOR, $path ?? self::Path(self::Env())) as $dir)
            foreach ($names as $n)
                if ($dir !== '' && Places::Runs($f = rtrim($dir, '/\\') . Places::Sep() . $n))
                    return $f;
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
        if ($argv !== [] && ($full = self::Which((string)$argv[0], self::Path($vars))) !== null)
            $argv[0] = $full;
        $p = @proc_open($argv, $spec, $pipes, $cwd, $vars);
        if (!is_resource($p))
            return ['code' => 127, 'out' => "Couldn't start {$argv[0]}.", 'timedOut' => false];
        if ($input !== null)
            fwrite($pipes[0], $input);
        fclose($pipes[0]);
        // Windows can't select() on a pipe: PHP's reads there wait for data on their own, a while at most.
        $select = !Places::IsWindows();
        if ($select)
            stream_set_blocking($pipes[1], false);
        $out = '';
        $end = microtime(true) + $timeout;
        $timedOut = false;
        while (true)
        {
            $read = [$pipes[1]];
            $w = $e = null;
            if (!$select || @stream_select($read, $w, $e, 0, 200000))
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

    /**
     * Starts a program that goes on without us (bin/job.php, bin/batch.php): on Linux in its own session (setsid -f),
     * so it outlives the request and can be stopped as a whole (its process group); on Windows through the launcher
     * (Desktop::Start: a program PHP starts itself there dies with the app) or, in a browser, in a process group of
     * its own. Its stderr goes to $errFile when given, else nowhere. False when it couldn't start.
     */
    public static function Detach(array $argv, ?string $cwd = null, ?string $errFile = null): bool
    {
        $null = Places::Null();
        $io = [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $errFile ?? $null, 'a']];
        if (Places::IsWindows())
        {
            if (Desktop::IsDesktop())
            {
                try
                {
                    return Desktop::Start($argv[0], array_slice($argv, 1), $cwd) > 0;
                }
                catch (DesktopException)
                {
                    return false;
                }
            }
            $p = @proc_open($argv, $io, $pipes, $cwd, self::Env(), ['bypass_shell' => true, 'create_process_group' => true]);
            return is_resource($p);
        }
        $setsid = self::Which('setsid');
        $p = @proc_open($setsid ? [$setsid, '-f', ...$argv] : $argv, $io, $pipes, $cwd, self::Env());
        if (!is_resource($p))
            return false;
        if ($setsid)
            proc_close($p);       // setsid -f has already handed it on
        return true;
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
