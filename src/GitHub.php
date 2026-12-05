<?php

namespace XeDeploy;

/**
 * What GitHub knows about a project: its releases, the Actions runs that build them, and which secrets and
 * variables the repository has (names only: GitHub never gives values back). Through `gh api` when gh is installed
 * and signed in (private repositories, secrets), else GitHub's public API (public repositories, 60 calls an hour:
 * answers are cached). Tests set $api = fn(string $path): ?array.
 */
final class GitHub
{
    public static ?\Closure $api = null;
    /** Seconds an answer is reused: runs change quickly while a release builds, the rest doesn't. */
    public const FRESH = ['runs' => 20, 'releases' => 120, 'secrets' => 300, 'variables' => 300, 'user' => 600];

    /** Why the last call got nothing, in words (rate limit, not found, not signed in…), or null. */
    public static ?string $problem = null;

    private static ?string $cacheDir = null;
    private static ?bool $gh = null;

    public static function SetCache(string $dir): void
    {
        @mkdir($dir, 0775, true);
        self::$cacheDir = $dir;
    }

    /** "owner/repo" from a remote's address (https or ssh, github.com only), or null. */
    public static function RepoOf(string $url): ?string
    {
        if (preg_match('~^(?:https://(?:[^@/]+@)?github\.com/|git@github\.com:|ssh://git@github\.com/)([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?$~', trim($url), $m))
            return "$m[1]/$m[2]";
        return null;
    }

    public static function ValidRepo(string $repo): bool
    {
        return (bool)preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repo);
    }

    /** Whether gh is installed and signed in (asked once a request). */
    public static function SignedIn(): bool
    {
        if (self::$api)
            return true;
        return self::$gh ??= Proc::Which('gh') !== null && Proc::Run(['gh', 'auth', 'status'], null, 15)['code'] === 0;
    }

    /** gh's account name, or null. */
    public static function User(): ?string
    {
        $u = self::SignedIn() ? self::Api('user', 'user') : null;
        return is_string($u['login'] ?? null) ? $u['login'] : null;
    }

    /** The newest releases: tag, name, when, draft/prerelease, link, files. Null when GitHub couldn't be asked. */
    public static function Releases(string $repo, int $n = 10, bool $fresh = false): ?array
    {
        $data = self::Api("repos/$repo/releases?per_page=$n", 'releases', $fresh);
        if (!is_array($data) || !array_is_list($data))
            return null;
        return array_map(fn($r) => [
            'tag' => (string)($r['tag_name'] ?? ''),
            'name' => (string)($r['name'] ?? ''),
            'published' => $r['published_at'] ?? null,
            'draft' => !empty($r['draft']),
            'prerelease' => !empty($r['prerelease']),
            'url' => (string)($r['html_url'] ?? ''),
            'assets' => array_map(fn($a) => ['name' => (string)$a['name'], 'size' => (int)$a['size'], 'downloads' => (int)($a['download_count'] ?? 0)], $r['assets'] ?? []),
        ], $data);
    }

    /**
     * The newest Actions runs (all workflows, or the ones for $ref: a tag or a branch): workflow, ref, event,
     * status (queued|in_progress|completed), conclusion (success|failure|cancelled|…), link, times.
     */
    public static function Runs(string $repo, ?string $ref = null, int $n = 10, bool $fresh = false): ?array
    {
        $q = "repos/$repo/actions/runs?per_page=$n" . ($ref !== null ? '&branch=' . rawurlencode($ref) : '');
        $data = self::Api($q, 'runs', $fresh);
        if (!is_array($data['workflow_runs'] ?? null))
            return null;
        return array_map(fn($r) => [
            'id' => (int)$r['id'],
            'workflow' => (string)($r['name'] ?? ''),
            'ref' => (string)($r['head_branch'] ?? ''),
            'event' => (string)($r['event'] ?? ''),
            'status' => (string)($r['status'] ?? ''),
            'conclusion' => $r['conclusion'] ?? null,
            'url' => (string)($r['html_url'] ?? ''),
            'started' => $r['run_started_at'] ?? $r['created_at'] ?? null,
            'updated' => $r['updated_at'] ?? null,
            'commit' => substr((string)($r['head_sha'] ?? ''), 0, 7),
        ], $data['workflow_runs']);
    }

    /** The names of the repository's Actions secrets, or null when they can't be read (needs gh, and admin rights). */
    public static function Secrets(string $repo, bool $fresh = false): ?array
    {
        if (!self::SignedIn())
            return null;
        $data = self::Api("repos/$repo/actions/secrets?per_page=100", 'secrets', $fresh);
        return is_array($data['secrets'] ?? null) ? array_column($data['secrets'], 'name') : null;
    }

    /** The repository's Actions variables (name => value: they aren't secret), or null. */
    public static function Variables(string $repo, bool $fresh = false): ?array
    {
        if (!self::SignedIn())
            return null;
        $data = self::Api("repos/$repo/actions/variables?per_page=100", 'variables', $fresh);
        if (!is_array($data['variables'] ?? null))
            return null;
        return array_column($data['variables'], 'value', 'name');
    }

    /** Forget cached answers about $repo (after a release, so the next look is fresh). */
    public static function Forget(string $repo): void
    {
        if (self::$cacheDir === null)
            return;
        foreach (glob(self::$cacheDir . '/' . self::Key($repo) . '-*.json') ?: [] as $f)
            @unlink($f);
    }

    /** One GET of GitHub's REST API: the decoded answer, or null. */
    private static function Api(string $path, string $kind, bool $fresh = false): mixed
    {
        if (self::$api)
            return (self::$api)($path);
        $repo = preg_match('~^repos/([^/]+/[^/?]+)~', $path, $m) ? $m[1] : '_';
        $cache = self::$cacheDir ? self::$cacheDir . '/' . self::Key($repo) . '-' . sha1($path) . '.json' : null;
        if (!$fresh && $cache && is_file($cache) && time() - filemtime($cache) < (self::FRESH[$kind] ?? 60))
            return json_decode((string)file_get_contents($cache), true);
        if (self::SignedIn())
        {
            $r = Proc::Run(['gh', 'api', '-H', 'Accept: application/vnd.github+json', $path], null, 30);
            $body = $r['code'] === 0 ? $r['out'] : null;
            if ($body === null)
                self::$problem = 'gh api: ' . mb_substr(trim($r['out']), 0, 300);
        }
        else
        {
            $body = Http::Get("https://api.github.com/$path");
            if ($body === null)
                self::$problem = str_contains((string)Http::$lastProblem, 'rate limit')
                    ? 'GitHub\'s limit for signed-out use (60 asks an hour) is reached: sign in with gh (gh auth login) for a much higher one.'
                    : (Http::$lastProblem === 'Not Found' ? 'GitHub says it doesn\'t exist: a private repository needs gh auth login.' : Http::$lastProblem);
        }
        $data = $body === null ? null : json_decode($body, true);
        if ($data === null)
            return null;
        if ($cache)
            @file_put_contents($cache, json_encode($data));
        return $data;
    }

    private static function Key(string $repo): string
    {
        return preg_replace('~[^A-Za-z0-9_.-]~', '_', strtolower($repo));
    }
}
