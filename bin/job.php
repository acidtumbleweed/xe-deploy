<?php

// Runs one job (see src/Jobs.php): php bin/job.php <jobs>/<id>.json
// Started on its own by Jobs::Spawn, its output already going to <id>.log. Runs the steps in order and writes
// <id>.exit with how it ended. No autoload here: it's small and starts for every release.

$specFile = $argv[1] ?? '';
$spec = is_file($specFile) ? json_decode((string)file_get_contents($specFile), true) : null;
if (!is_array($spec))
{
    fwrite(STDERR, "No job at $specFile\n");
    exit(2);
}
$base = substr($specFile, 0, -5);
file_put_contents("$base.pid", (string)getmypid());
$log = "$base.log";
$finish = function (array $exit) use ($base) {
    file_put_contents("$base.exit", json_encode($exit + ['at' => time()], JSON_UNESCAPED_SLASHES));
};

$steps = $spec['steps'] ?? [];
foreach ($steps as $i => $step)
{
    $label = $step['label'] ?? implode(' ', $step['argv'] ?? []);
    file_put_contents($log, ($i ? "\n" : '') . "▶ $label\n", FILE_APPEND);
    // A file to write (e.g. a manifest into a folder an earlier step made).
    if (isset($step['write']))
    {
        $ok = is_dir(dirname($step['write']['path'])) && file_put_contents($step['write']['path'], $step['write']['content']) !== false;
        file_put_contents($log, $ok ? "Wrote {$step['write']['path']}\n" : "Couldn't write {$step['write']['path']}\n", FILE_APPEND);
        if (!$ok)
        {
            $finish(['code' => 1, 'step' => $i]);
            exit(1);
        }
        continue;
    }
    $cwd = $step['cwd'] ?? null;
    if ($cwd !== null && !is_dir($cwd))
    {
        file_put_contents($log, "The folder $cwd isn't there.\n", FILE_APPEND);
        $finish(['code' => 1, 'step' => $i]);
        exit(1);
    }
    $windows = DIRECTORY_SEPARATOR === '\\';
    $null = $windows ? 'NUL' : '/dev/null';
    $io = [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
    // Started by its full path on the job's PATH (proc_open would look a bare name up on our own, shorter PATH).
    $jobPath = (string)getenv('PATH');
    foreach ($spec['env'] ?? [] as $k => $v)
        if (strcasecmp((string)$k, 'PATH') === 0)
            $jobPath = (string)$v;
    $argvStep = $step['argv'];
    $bare = !str_contains($argvStep[0], '/') && !str_contains($argvStep[0], '\\');
    if ($bare)
    {
        $names = $windows && !preg_match('~\.(exe|cmd|bat)$~i', $argvStep[0]) ? ["{$argvStep[0]}.exe", "{$argvStep[0]}.cmd", "{$argvStep[0]}.bat"] : [$argvStep[0]];
        foreach (explode(PATH_SEPARATOR, $jobPath) as $dir)
            foreach ($names as $n)
                if ($dir !== '' && is_file($f = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $n) && ($windows || is_executable($f)))
                {
                    $argvStep[0] = $f;
                    break 2;
                }
    }
    $p = @proc_open($argvStep, $io, $pipes, $cwd, $spec['env'] ?? null);
    if (!is_resource($p))
    {
        $name = $step['argv'][0];
        $where = $windows ? "put its folder on the PATH (Settings → System → Environment variables), then open xe-deploy again."
            : "link it into ~/.local/bin, or open xe-deploy from a terminal.";
        $searched = !$bare ? '' : "\nLooked for it in:\n  " . implode("\n  ", array_filter(explode(PATH_SEPARATOR, $jobPath))) . "\n"
            . "If it's somewhere else (`" . ($windows ? "where $name" : "command -v $name") . "` in a terminal says where), $where";
        file_put_contents($log, "Couldn't start $name: is it installed?$searched\n", FILE_APPEND);
        $finish(['code' => 127, 'step' => $i]);
        exit(1);
    }
    $code = proc_close($p);
    if ($code !== 0)
    {
        file_put_contents($log, "\n✗ That ended with code $code.\n", FILE_APPEND);
        $finish(['code' => $code, 'step' => $i]);
        exit(1);
    }
}
file_put_contents($log, "\n✓ Done.\n", FILE_APPEND);
$finish(['code' => 0]);
