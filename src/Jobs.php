<?php

namespace XeDeploy;

/**
 * Longer work (composer, building an app, running one, downloading phpxe-desktop) as background jobs: a JSON spec
 * in <data>/jobs, run by bin/job.php in its own session (setsid), so it outlives the request that started it and can
 * be stopped as a whole (its process group). The page follows <id>.log; <id>.exit holds how it ended.
 *
 * A job is a list of steps (argument lists, never shell strings); the first that fails ends it.
 */
final class Jobs
{
    public const KEEP = 60;

    public function __construct(private string $dir)
    {
        @mkdir($dir, 0775, true);
    }

    /**
     * @param list<array{label: string, argv?: list<string>, cwd?: ?string, write?: array{path: string, content: string}}> $steps
     * @param array $meta anything to keep with it: kind, project, then (what to do once it worked)
     */
    public function Start(string $title, array $steps, array $meta = [], array $env = []): string
    {
        if ($steps === [])
            throw new \InvalidArgumentException('Nothing to run.');
        foreach ($steps as $s)
            if ((!is_array($s['argv'] ?? null) || $s['argv'] === []) && !isset($s['write']['path'], $s['write']['content']))
                throw new \InvalidArgumentException('A step without a command.');
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $spec = $meta + ['id' => $id, 'title' => $title, 'steps' => $steps, 'env' => Proc::Env($env), 'started' => time()];
        $spec['id'] = $id;
        file_put_contents("$this->dir/$id.json", json_encode($spec, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        touch("$this->dir/$id.log");
        $runner = dirname(__DIR__) . '/bin/job.php';
        $setsid = Proc::Which('setsid');
        $script = Proc::Script($runner, "$this->dir/$id.json");
        $argv = $setsid ? [$setsid, '-f', ...$script] : $script;
        $io = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "$this->dir/$id.log", 'a']];
        $p = proc_open($argv, $io, $pipes, null, Proc::Env());
        if (!is_resource($p))
            throw new \RuntimeException('The job couldn\'t start.');
        if ($setsid)
            proc_close($p);       // setsid -f has already handed it on
        $this->Prune();
        return $id;
    }

    /** @return array|null the job: spec, state (running|ok|failed|stopped|lost), exit, log from byte $from */
    public function Get(string $id, int $from = 0): ?array
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$/', $id) || !is_file("$this->dir/$id.json"))
            return null;
        $spec = json_decode((string)file_get_contents("$this->dir/$id.json"), true) ?: [];
        unset($spec['env']);
        $exit = is_file("$this->dir/$id.exit") ? json_decode((string)file_get_contents("$this->dir/$id.exit"), true) : null;
        $pid = (int)@file_get_contents("$this->dir/$id.pid");
        if ($exit !== null)
            $state = $exit['state'] ?? (($exit['code'] ?? 1) === 0 ? 'ok' : 'failed');
        elseif ($pid > 0 && !self::Alive($pid) || $pid === 0 && time() - (int)($spec['started'] ?? 0) > 20)
            $state = 'lost';
        else
            $state = 'running';
        $log = '';
        $size = (int)@filesize("$this->dir/$id.log");
        if ($from < $size)
        {
            $f = fopen("$this->dir/$id.log", 'r');
            fseek($f, $from);
            $log = (string)fread($f, min(1 << 20, $size - $from));
            fclose($f);
        }
        return $spec + ['state' => $state, 'exit' => $exit, 'log' => Proc::Plain($log), 'next' => $from + strlen($log)];
    }

    /** @return list<array> the newest first; with $project, only that project's */
    public function List(?string $project = null, int $limit = 20): array
    {
        $out = [];
        $files = glob("$this->dir/*.json") ?: [];
        rsort($files);
        foreach ($files as $f)
        {
            $job = $this->Get(basename($f, '.json'), PHP_INT_MAX);
            if ($job === null || $project !== null && ($job['project'] ?? null) !== $project)
                continue;
            unset($job['log'], $job['steps']);
            $out[] = $job;
            if (count($out) >= $limit)
                break;
        }
        return $out;
    }

    /** The running job of this kind for this project, if any (one "run" per app at a time). */
    public function Running(string $kind, ?string $project = null): ?array
    {
        foreach ($this->List($project, self::KEEP) as $job)
            if (($job['kind'] ?? '') === $kind && $job['state'] === 'running')
                return $job;
        return null;
    }

    public function Stop(string $id): bool
    {
        $job = $this->Get($id, PHP_INT_MAX);
        if ($job === null || $job['state'] !== 'running')
            return false;
        $pid = (int)@file_get_contents("$this->dir/$id.pid");
        if ($pid > 1)
        {
            // The whole group: the runner and everything it started (setsid made it the group's leader).
            Proc::Run(['kill', '-TERM', '--', "-$pid"], null, 5);
            for ($i = 0; $i < 30 && self::Alive($pid); $i++)
                usleep(100000);
            if (self::Alive($pid))
                Proc::Run(['kill', '-KILL', '--', "-$pid"], null, 5);
        }
        if (!is_file("$this->dir/$id.exit"))
            file_put_contents("$this->dir/$id.exit", json_encode(['state' => 'stopped', 'code' => null, 'at' => time()]));
        file_put_contents("$this->dir/$id.log", "\n■ Stopped.\n", FILE_APPEND);
        return true;
    }

    public static function Alive(int $pid): bool
    {
        if (!is_dir("/proc/$pid"))
            return false;
        $stat = (string)@file_get_contents("/proc/$pid/stat");
        // A zombie (Z) has finished.
        return !preg_match('/^\d+ \(.*\) Z/s', $stat);
    }

    private function Prune(): void
    {
        $files = glob("$this->dir/*.json") ?: [];
        rsort($files);
        foreach (array_slice($files, self::KEEP) as $f)
        {
            $id = basename($f, '.json');
            if ($this->Get($id, PHP_INT_MAX)['state'] === 'running')
                continue;
            foreach (['json', 'log', 'exit', 'pid'] as $ext)
                @unlink("$this->dir/$id.$ext");
        }
    }
}
