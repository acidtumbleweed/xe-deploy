<?php

// Runs a batch of releases (see src/Batch.php): php bin/batch.php <jobs>/batch-<id>.json
// Started on its own by Jobs::Spawn. Each item is a queued release job: it runs them one after another with
// bin/job.php (as its child, so stopping the batch stops the release it's on), goes on after a failure, writes
// each item's state into the batch file as it goes and batch-<id>.exit at the end.

require dirname(__DIR__) . '/vendor/autoload.php';

use Phpxe\Desktop\Places;
use XeDeploy\Proc;

$file = $argv[1] ?? '';
$batch = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
if (!is_array($batch))
{
    fwrite(STDERR, "No batch at $file\n");
    exit(2);
}
$base = substr($file, 0, -5);
$dir = dirname($file);
file_put_contents("$base.pid", (string)getmypid());
$save = function () use ($file, &$batch) {
    file_put_contents($file, json_encode($batch, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
};
$ok = 0;
$failed = 0;
foreach ($batch['items'] as $i => $item)
{
    $jobFile = "$dir/{$item['job']}.json";
    $spec = is_file($jobFile) ? json_decode((string)file_get_contents($jobFile), true) : null;
    if (!is_array($spec) || empty($spec['queued']))
    {
        // Taken back (Jobs::Drop), or already run: not ours to run.
        $batch['items'][$i]['state'] = 'skipped';
        $save();
        continue;
    }
    unset($spec['queued']);
    $spec['started'] = time();
    file_put_contents($jobFile, json_encode($spec, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    $batch['items'][$i]['state'] = 'running';
    $save();
    $io = [0 => ['file', Places::Null(), 'r'], 1 => ['file', Places::Null(), 'w'], 2 => ['file', "$dir/{$item['job']}.log", 'a']];
    $p = @proc_open(Proc::Script(__DIR__ . '/job.php', $jobFile), $io, $pipes, null, Proc::Env());
    if (is_resource($p))
        proc_close($p);
    $exit = is_file("$dir/{$item['job']}.exit") ? json_decode((string)file_get_contents("$dir/{$item['job']}.exit"), true) : null;
    $state = is_array($exit) ? ($exit['state'] ?? (($exit['code'] ?? 1) === 0 ? 'ok' : 'failed')) : 'failed';
    if (!is_array($exit))
        file_put_contents("$dir/{$item['job']}.exit", json_encode(['state' => 'failed', 'code' => 1, 'at' => time()]));
    $batch['items'][$i]['state'] = $state;
    $state === 'ok' ? $ok++ : $failed++;
    $save();
}
file_put_contents("$base.exit", json_encode(['state' => $failed ? 'failed' : 'ok', 'ok' => $ok, 'failed' => $failed, 'at' => time()], JSON_UNESCAPED_SLASHES));
