<?php

namespace XeDeploy;

/** Git in a project's folder: always `git` with an argument list, never asking for a password or opening an editor. */
final class Git
{
    public const ENV = ['GIT_TERMINAL_PROMPT' => '0', 'GIT_EDITOR' => 'true', 'GIT_PAGER' => 'cat', 'LC_ALL' => 'C'];

    /** @return array{code: int, out: string, timedOut: bool} */
    public static function Run(string $root, array $args, int $timeout = 30): array
    {
        return Proc::Run(['git', '-c', 'color.ui=false', '-c', 'core.quotepath=false', ...$args], $root, $timeout, self::ENV);
    }

    /** The output, or null when git said no. */
    public static function Out(string $root, array $args, int $timeout = 30): ?string
    {
        $r = self::Run($root, $args, $timeout);
        return $r['code'] === 0 ? rtrim($r['out'], "\n") : null;
    }

    /**
     * `git fetch --tags --prune origin` in every folder at once (a batch plans ten projects in the time of one).
     * @return array<string, bool> per folder, whether the fetch worked
     */
    public static function FetchMany(array $roots, int $timeout = 60): array
    {
        $procs = [];
        $out = [];
        $argv = ['git', '-c', 'color.ui=false', 'fetch', '--tags', '--prune', 'origin'];
        $env = Proc::Env(self::ENV);
        if (($git = Proc::Which('git', Proc::Path($env))) !== null)
            $argv[0] = $git;
        $null = \Phpxe\Desktop\Places::Null();
        $io = [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']];
        foreach (array_unique($roots) as $root)
        {
            $p = is_dir($root) ? @proc_open($argv, $io, $pipes, $root, $env) : false;
            if (is_resource($p))
                $procs[$root] = $p;
            else
                $out[$root] = false;
        }
        $end = microtime(true) + $timeout;
        while ($procs)
        {
            foreach ($procs as $root => $p)
            {
                $st = proc_get_status($p);
                if (!$st['running'])
                {
                    $out[$root] = $st['exitcode'] === 0;
                    proc_close($p);
                    unset($procs[$root]);
                }
            }
            if ($procs && microtime(true) > $end)
            {
                foreach ($procs as $root => $p)
                {
                    proc_terminate($p);
                    proc_close($p);
                    $out[$root] = false;
                }
                break;
            }
            if ($procs)
                usleep(50000);
        }
        return $out;
    }

    public static function Available(): bool
    {
        return Proc::Which('git') !== null;
    }

    public static function IsRepo(string $root): bool
    {
        return is_dir($root) && self::Out($root, ['rev-parse', '--is-inside-work-tree']) === 'true'
            && realpath((string)self::Out($root, ['rev-parse', '--show-toplevel'])) === realpath($root);
    }

    /**
     * Where the project stands: branch, its upstream and how far apart they are (as of the last fetch), uncommitted
     * files, the newest release tag and the commits since it.
     */
    public static function Status(string $root, string $prefix = 'v'): array
    {
        $branch = self::Out($root, ['symbolic-ref', '--quiet', '--short', 'HEAD']);
        $upstream = self::Out($root, ['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
        $ahead = $behind = 0;
        if ($upstream !== null && ($c = self::Out($root, ['rev-list', '--left-right', '--count', 'HEAD...@{u}'])) !== null)
            [$ahead, $behind] = array_map('intval', preg_split('/\s+/', trim($c)));
        $changed = [];
        foreach (explode("\n", (string)self::Out($root, ['status', '--porcelain=v1', '--untracked-files=normal'])) as $line)
            if (strlen($line) > 3)
                $changed[] = ['xy' => substr($line, 0, 2), 'path' => substr($line, 3)];
        $tags = self::Tags($root, $prefix);
        $last = $tags[0] ?? null;
        $since = self::Commits($root, $last ? "refs/tags/{$last['name']}..HEAD" : 'HEAD', 200);
        // The address as configured (get-url would apply url.*.insteadOf rewrites).
        $remote = self::Out($root, ['config', '--get', 'remote.origin.url']);
        $fetchHead = "$root/.git/FETCH_HEAD";
        return [
            'branch' => $branch,
            'defaultBranch' => self::DefaultBranch($root),
            'upstream' => $upstream,
            'ahead' => $ahead,
            'behind' => $behind,
            'changed' => array_slice($changed, 0, 200),
            'changedCount' => count($changed),
            'head' => self::Out($root, ['rev-parse', '--short', 'HEAD']),
            'lastCommit' => self::Commits($root, 'HEAD', 1)[0] ?? null,
            'tags' => array_slice($tags, 0, 30),
            'lastTag' => $last,
            'since' => $since,
            'remote' => $remote,
            'github' => $remote ? (GitHub::RepoOf($remote) ?? GitHub::RepoOf((string)self::Out($root, ['remote', 'get-url', 'origin']))) : null,
            'fetchedAt' => is_file($fetchHead) ? filemtime($fetchHead) : null,
        ];
    }

    /** The branch origin's HEAD points at (main, master…), else the one called main or master, else null. */
    public static function DefaultBranch(string $root): ?string
    {
        $head = self::Out($root, ['symbolic-ref', '--quiet', '--short', 'refs/remotes/origin/HEAD']);
        if ($head !== null && str_starts_with($head, 'origin/'))
            return substr($head, 7);
        foreach (['main', 'master'] as $b)
            if (self::Out($root, ['rev-parse', '--verify', '--quiet', "refs/heads/$b"]) !== null)
                return $b;
        return null;
    }

    /**
     * Release tags (<prefix><version>), newest version first: name, version, date, commit, whether it's on origin
     * (as of the last fetch: refs/tags from `git ls-remote` aren't kept, so it's what `git fetch --tags` brought).
     */
    public static function Tags(string $root, string $prefix = 'v'): array
    {
        $out = self::Out($root, ['for-each-ref', '--format=%(refname:short)%09%(creatordate:iso-strict)%09%(*objectname)%(objectname)', 'refs/tags']);
        $tags = [];
        foreach (explode("\n", (string)$out) as $line)
        {
            $p = explode("\t", $line);
            if (count($p) < 3 || !str_starts_with($p[0], $prefix))
                continue;
            $v = substr($p[0], strlen($prefix));
            if (!Version::Valid($v))
                continue;
            $tags[] = ['name' => $p[0], 'version' => $v, 'date' => $p[1], 'commit' => substr($p[2], 0, 40)];
        }
        usort($tags, fn($a, $b) => Version::Compare($b['version'], $a['version']));
        return $tags;
    }

    /** Commits in $range, newest first: hash, short, subject, author, date. */
    public static function Commits(string $root, string $range, int $max = 100): array
    {
        $out = self::Out($root, ['log', "--max-count=$max", '--format=%H%x1f%h%x1f%s%x1f%an%x1f%aI', $range, '--']);
        $list = [];
        foreach (explode("\n", (string)$out) as $line)
        {
            $p = explode("\x1f", $line);
            if (count($p) === 5)
                $list[] = ['hash' => $p[0], 'short' => $p[1], 'subject' => $p[2], 'author' => $p[3], 'date' => $p[4]];
        }
        return $list;
    }

    public static function TagExists(string $root, string $tag): bool
    {
        return self::Out($root, ['rev-parse', '--verify', '--quiet', "refs/tags/$tag"]) !== null;
    }

    /** Whether origin has $tag (asks origin: a network call). Null when origin couldn't be asked. */
    public static function RemoteTag(string $root, string $tag, int $timeout = 20): ?bool
    {
        $r = self::Run($root, ['ls-remote', '--tags', 'origin', "refs/tags/$tag"], $timeout);
        return $r['code'] === 0 ? trim($r['out']) !== '' : null;
    }

    /** Whether $commit is on any of origin's branches (as of the last fetch). */
    public static function Pushed(string $root, string $commit): bool
    {
        return trim((string)self::Out($root, ['branch', '-r', '--contains', $commit])) !== '';
    }
}
