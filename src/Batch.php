<?php

namespace XeDeploy;

/**
 * Releasing several projects in one go: Plans() = every project's plan at once (one parallel fetch, then
 * Release::Plan without fetching), Start() = a release job per project (Release::Steps, queued) and bin/batch.php,
 * which runs them one after another (a failing release doesn't stop the next: each project stands on its own), Get()
 * = where the batch stands. A batch is a JSON file beside the jobs, batch-<id>.json (+ .pid, .exit), and each of its
 * releases is an ordinary release job: the project's page follows it, Undo / Push again work on it as always.
 */
final class Batch
{
    public const KEEP = 20;

    public function __construct(private Jobs $jobs)
    {
    }

    /**
     * What releasing each project would do, as the batch dialog shows it. $items = [{path, version?}]: without a
     * version, the suggested one (Release::Suggest). Fetches every project at once first.
     * @return list<array{path: string, name: string, version: string, lastTag: ?string, pendingVersion: ?string,
     *   unreleased: int, suggest: array, plan: array}>
     */
    public static function Plans(array $items, bool $fetch = true): array
    {
        $fetched = $fetch ? Git::FetchMany(array_column($items, 'path')) : [];
        $out = [];
        foreach ($items as $item)
        {
            $root = $item['path'];
            $o = Release::Overview($root);
            $version = (string)($item['version'] ?? '') !== '' ? ltrim((string)$item['version'], 'v') : $o['suggest']['default'];
            $plan = Release::Plan($root, $version, false);
            if (($fetched[$root] ?? true) === false)
                array_unshift($plan['checks'], ['level' => 'warn', 'label' => 'Couldn\'t ask GitHub what\'s new', 'detail' => 'git fetch failed: offline, or the remote is gone.']);
            $out[] = [
                'path' => $root,
                'name' => $o['name'],
                'version' => $version,
                'lastTag' => $o['git']['lastTag']['name'] ?? null,
                'pendingVersion' => $o['pendingVersion'],
                'unreleased' => $o['unreleased'],
                'suggest' => $o['suggest'],
                'plan' => $plan,
            ];
        }
        return $out;
    }

    /**
     * Queues a release job per item ($items = [{path, version, notes?, tests?}], each planned again) and starts the
     * runner. Throws InvalidArgumentException when a project isn't ready (nothing is queued then), when one of them
     * has a release running or waiting already, or when a batch is running.
     */
    public function Start(array $items, bool $fetch = true): string
    {
        if ($items === [])
            throw new \InvalidArgumentException('Nothing to release: tick at least one project.');
        if ($this->Running() !== null)
            throw new \InvalidArgumentException('A batch is running already: wait for it, or stop it.');
        foreach ($items as $item)
            foreach ($this->jobs->List($item['path'], Jobs::KEEP) as $j)
                if (($j['kind'] ?? '') === 'release' && in_array($j['state'], ['running', 'queued'], true))
                    throw new \InvalidArgumentException('A release of ' . Projects::NameOf($item['path']) . ' is ' . ($j['state'] === 'running' ? 'running' : 'waiting') . ' already.');
        $plans = self::Plans($items, $fetch);
        $notReady = [];
        foreach ($plans as $p)
            if (!$p['plan']['ok'])
                $notReady[] = $p['name'] . ': ' . implode('; ', array_column(array_filter($p['plan']['checks'], fn($c) => $c['level'] === 'error'), 'label'));
        if ($notReady)
            throw new \InvalidArgumentException("Not ready: " . implode(' · ', $notReady));

        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $queued = [];
        foreach ($plans as $i => $p)
        {
            $item = $items[$i];
            $root = $p['path'];
            $plan = $p['plan'];
            $notes = is_string($item['notes'] ?? null) ? $item['notes'] : $plan['notes'];
            $tests = array_values(array_filter((array)($item['tests'] ?? array_column($plan['tests'], 'id')), 'is_string'));
            $name = $p['name'];
            $job = $this->jobs->Queue("Release $name {$plan['tag']}", Release::Steps($root, $plan, $tests, $notes, $name), [
                'kind' => 'release', 'project' => $root, 'tag' => $plan['tag'], 'version' => $plan['version'], 'branch' => $plan['branch'],
                'startHead' => $plan['head'], 'repo' => $plan['repo'], 'workflow' => $plan['workflow'] !== null,
                'notes' => trim(mb_substr($notes, 0, Release::MAX_NOTES)), 'name' => $name, 'batch' => $id,
            ]);
            $queued[] = ['path' => $root, 'name' => $name, 'job' => $job, 'tag' => $plan['tag'], 'version' => $plan['version'], 'repo' => $plan['repo'],
                'workflow' => $plan['workflow'] !== null, 'state' => 'queued'];
            if ($plan['repo'])
                GitHub::Forget($plan['repo']);
        }
        $file = $this->File($id);
        file_put_contents($file, json_encode(['id' => $id, 'title' => 'Release ' . count($queued) . ' projects', 'items' => $queued, 'started' => time()], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        touch(substr($file, 0, -5) . '.log');
        try
        {
            Jobs::Spawn(Proc::Script(dirname(__DIR__) . '/bin/batch.php', $file), substr($file, 0, -5) . '.log');
        }
        catch (\Throwable $e)
        {
            foreach ($queued as $q)
                $this->jobs->Drop($q['job']);
            @unlink($file);
            throw $e;
        }
        $this->Prune();
        return $id;
    }

    /**
     * The batch with every item's state (from its job: queued, running, ok, failed, stopped, skipped) and the step
     * it's on, or null.
     */
    public function Get(string $id): ?array
    {
        $file = $this->File($id);
        if ($file === null || !is_file($file))
            return null;
        $batch = json_decode((string)file_get_contents($file), true) ?: [];
        $base = substr($file, 0, -5);
        $exit = is_file("$base.exit") ? json_decode((string)file_get_contents("$base.exit"), true) : null;
        $pid = (int)@file_get_contents("$base.pid");
        if ($exit !== null)
            $state = $exit['state'] ?? 'ok';
        elseif ($pid > 0 && !Jobs::Alive($pid) || $pid === 0 && time() - (int)($batch['started'] ?? 0) > 20)
            $state = 'lost';
        else
            $state = 'running';
        $items = [];
        foreach ($batch['items'] ?? [] as $item)
        {
            $job = $this->jobs->Get((string)$item['job'], 0);
            if ($job !== null && $item['state'] !== 'skipped')
            {
                $item['state'] = $job['state'];
                $steps = preg_match_all('/^▶ (.+)$/m', $job['log'], $m) ? $m[1] : [];
                $item['step'] = $steps ? end($steps) : null;
                $item['steps'] = count($steps);
            }
            elseif ($job === null && $item['state'] === 'queued')
                $item['state'] = 'skipped';
            $items[] = $item;
        }
        $batch['items'] = $items;
        return $batch + ['state' => $state, 'exit' => $exit];
    }

    /**
     * The newest batch, or null: the running one while there is one. Two batches started in the same second order
     * by the random part of their ids, so the newest name isn't always the newest batch; the running one always is.
     */
    public function Latest(): ?array
    {
        return $this->Running() ?? ($this->All()[0] ?? null);
    }

    /** The batch running right now, or null (one at a time). */
    public function Running(): ?array
    {
        foreach ($this->All() as $b)
            if ($b['state'] === 'running')
                return $b;
        return null;
    }

    /** Every kept batch, newest name first. */
    private function All(): array
    {
        $files = glob($this->jobs->Dir() . '/batch-*.json') ?: [];
        rsort($files);
        $all = [];
        foreach ($files as $f)
            if (($b = $this->Get(substr(basename($f, '.json'), 6))) !== null)
                $all[] = $b;
        return $all;
    }

    /**
     * Stops a running batch: the runner and the release it's on end (that release is marked stopped: its project's
     * page offers Undo / Push again), releases still waiting are taken back as if never asked for.
     */
    public function Stop(string $id): bool
    {
        $batch = $this->Get($id);
        if ($batch === null || $batch['state'] !== 'running')
            return false;
        $base = substr((string)$this->File($id), 0, -5);
        $pid = (int)@file_get_contents("$base.pid");
        if ($pid > 1)
            Jobs::Kill($pid);
        $stored = json_decode((string)file_get_contents("$base.json"), true) ?: [];
        foreach ($stored['items'] ?? [] as &$item)
        {
            $job = $this->jobs->Get((string)$item['job'], 0);
            if ($job === null)
                continue;
            if ($job['state'] === 'queued')
            {
                $this->jobs->Drop((string)$item['job']);
                $item['state'] = 'skipped';
            }
            elseif (in_array($job['state'], ['running', 'lost'], true))
            {
                $this->jobs->MarkStopped((string)$item['job']);
                $item['state'] = 'stopped';
            }
        }
        unset($item);
        file_put_contents("$base.json", json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        if (!is_file("$base.exit"))
            file_put_contents("$base.exit", json_encode(['state' => 'stopped', 'at' => time()]));
        return true;
    }

    private function File(string $id): ?string
    {
        return preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$/', $id) ? $this->jobs->Dir() . "/batch-$id.json" : null;
    }

    private function Prune(): void
    {
        $files = glob($this->jobs->Dir() . '/batch-*.json') ?: [];
        rsort($files);
        foreach (array_slice($files, self::KEEP) as $f)
        {
            $base = substr($f, 0, -5);
            $b = $this->Get(substr(basename($f, '.json'), 6));
            if ($b !== null && $b['state'] === 'running')
                continue;
            foreach (['json', 'log', 'exit', 'pid'] as $ext)
                @unlink("$base.$ext");
        }
    }
}
