<?php

// Runs one job (see src/Jobs.php): php bin/job.php <jobs>/<id>.json
// Started in its own session by setsid, its output already going to <id>.log. Runs the steps in order and writes
// <id>.exit with how it ended.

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
    $io = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
    // Started by its full path on the job's PATH (proc_open would look a bare name up on our own, shorter PATH).
    $argvStep = $step['argv'];
    if (!str_contains($argvStep[0], '/'))
        foreach (explode(':', (string)($spec['env']['PATH'] ?? getenv('PATH'))) as $dir)
            if ($dir !== '' && is_file("$dir/{$argvStep[0]}") && is_executable("$dir/{$argvStep[0]}"))
            {
                $argvStep[0] = "$dir/{$argvStep[0]}";
                break;
            }
    $p = @proc_open($argvStep, $io, $pipes, $cwd, $spec['env'] ?? null);
    if (!is_resource($p))
    {
        $name = $step['argv'][0];
        $searched = str_contains($name, '/') ? '' : "\nLooked for it in:\n  " . implode("\n  ", array_filter(explode(':', (string)($spec['env']['PATH'] ?? getenv('PATH'))))) . "\n"
            . "If it's somewhere else (`command -v $name` in a terminal says where), link it into ~/.local/bin, or open xe-deploy from a terminal.";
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
