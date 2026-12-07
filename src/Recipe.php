<?php

namespace XeDeploy;

/**
 * How a project is released: which files hold its version, what to check before a release, what the tag looks
 * like, and what GitHub does with the tag. Found from the project's own files; an optional xe-deploy.json at its
 * root adds to or overrides that:
 *
 *   {
 *     "tagPrefix": "v",
 *     "branch": "main",
 *     "versionFiles": [{ "file": "src/Config.php", "pattern": "VERSION = '([^']+)'" }],
 *     "checks": [{ "label": "Tests", "run": "composer test", "cwd": "" }],
 *     "noDetect": false
 *   }
 *
 * A version file is one of these kinds:
 *   json   a top-level "version" (phpxe-desktop.json, package.json, composer.json)
 *   cargo  [package] version in a Cargo.toml (and the same package's entry in the Cargo.lock beside it)
 *   regex  the first match of `pattern` (its first group is the version)
 */
final class Recipe
{
    public const CONFIG = 'xe-deploy.json';
    public const MAX_FILES = 12;
    public const MAX_CHECKS = 8;
    /** Secrets GitHub provides itself. */
    public const BUILTIN_SECRETS = ['GITHUB_TOKEN'];

    /**
     * @return array{tagPrefix: string, branch: ?string, versionFiles: list<array>, checks: list<array>,
     *   workflow: ?array, config: bool, problems: list<string>}
     */
    public static function For(string $root): array
    {
        $root = rtrim($root, '/');
        $problems = [];
        $config = [];
        if (is_file("$root/" . self::CONFIG))
        {
            $config = json_decode((string)file_get_contents("$root/" . self::CONFIG), true);
            if (!is_array($config))
            {
                $problems[] = self::CONFIG . ' isn\'t valid JSON: ' . json_last_error_msg();
                $config = [];
            }
        }
        $prefix = is_string($config['tagPrefix'] ?? null) && preg_match('/^[A-Za-z0-9._\/-]{0,20}$/', $config['tagPrefix']) ? $config['tagPrefix'] : 'v';
        $branch = is_string($config['branch'] ?? null) && preg_match('/^[A-Za-z0-9._\/-]{1,100}$/', $config['branch']) ? $config['branch'] : null;

        $files = empty($config['noDetect']) ? self::Detect($root) : [];
        foreach (is_array($config['versionFiles'] ?? null) ? $config['versionFiles'] : [] as $vf)
        {
            $f = self::Clean($root, $vf, $problems);
            if ($f !== null)
            {
                $files = array_values(array_filter($files, fn($x) => $x['file'] !== $f['file']));
                $files[] = $f;
            }
        }
        $files = array_slice($files, 0, self::MAX_FILES);
        foreach ($files as &$f)
        {
            $f['version'] = self::Read($root, $f);
            if ($f['version'] === null)
                $problems[] = "No version found in {$f['file']}.";
        }
        unset($f);

        $checks = empty($config['noDetect']) ? self::DetectChecks($root) : [];
        if (is_array($config['checks'] ?? null))
        {
            $checks = [];
            foreach ($config['checks'] as $c)
            {
                $argv = is_string($c['run'] ?? null) ? Proc::Split($c['run']) : [];
                $cwd = is_string($c['cwd'] ?? null) ? trim($c['cwd'], '/') : '';
                if ($argv === [] || !self::Inside($root, $cwd))
                {
                    $problems[] = 'A check in ' . self::CONFIG . ' needs "run" (and "cwd" inside the project).';
                    continue;
                }
                $checks[] = ['label' => is_string($c['label'] ?? null) ? $c['label'] : implode(' ', $argv), 'argv' => $argv, 'cwd' => $cwd];
            }
        }
        foreach ($checks as $i => &$c)
        {
            $c['id'] = 'c' . $i;
            // A check whose program isn't on this computer (no Rust here) can't run: it's offered unticked, and
            // `github` names a workflow that runs the same command on GitHub, if one does.
            $prog = (string)($c['argv'][0] ?? '');
            $c['missing'] = $prog !== '' && !str_contains($prog, '/') && Proc::Which($prog) === null;
            $c['github'] = $c['missing'] ? self::RunsOnGitHub($root, array_slice($c['argv'], 0, 2)) : null;
        }
        unset($c);

        return [
            'tagPrefix' => $prefix,
            'branch' => $branch,
            'versionFiles' => $files,
            'checks' => array_slice($checks, 0, self::MAX_CHECKS),
            'workflow' => self::Workflow($root),
            'config' => $config !== [],
            'problems' => $problems,
        ];
    }

    /** The project's version: what the first version file says (null when there's none). */
    public static function VersionOf(array $recipe): ?string
    {
        return $recipe['versionFiles'][0]['version'] ?? null;
    }

    /** The version files that don't say what the first one says. */
    public static function Disagree(array $recipe): array
    {
        $v = self::VersionOf($recipe);
        return array_values(array_filter($recipe['versionFiles'], fn($f) => $f['version'] !== null && $f['version'] !== $v));
    }

    // region version files

    private static function Detect(string $root): array
    {
        $out = [];
        foreach (['phpxe-desktop.json', 'package.json', 'composer.json'] as $name)
        {
            $data = is_file("$root/$name") ? json_decode((string)file_get_contents("$root/$name"), true) : null;
            if (is_array($data) && is_string($data['version'] ?? null))
                $out[] = ['file' => $name, 'kind' => 'json'];
        }
        // A Cargo crate at the root or one folder down (phpxe-desktop's launcher/).
        foreach (["$root/Cargo.toml", ...(glob("$root/*/Cargo.toml") ?: [])] as $toml)
        {
            $rel = substr($toml, strlen($root) + 1);
            if (!is_file($toml) || str_starts_with($rel, 'vendor/') || str_starts_with($rel, 'target/') || str_starts_with($rel, 'node_modules/'))
                continue;
            if (self::CargoPackage((string)file_get_contents($toml)) !== null)
                $out[] = ['file' => $rel, 'kind' => 'cargo'];
        }
        // xepress (and anything shaped like it): a PHP class constant VERSION in src/Config.php.
        if (is_file("$root/src/Config.php") && preg_match("/const VERSION = '" . Version::PATTERN . "'/", (string)file_get_contents("$root/src/Config.php")))
            $out[] = ['file' => 'src/Config.php', 'kind' => 'regex', 'pattern' => "const VERSION = '([^']+)'"];
        return $out;
    }

    private static function Clean(string $root, mixed $vf, array &$problems): ?array
    {
        $file = is_array($vf) && is_string($vf['file'] ?? null) ? trim($vf['file'], '/') : '';
        if ($file === '' || !self::Inside($root, $file) || !is_file("$root/$file"))
        {
            $problems[] = 'A version file in ' . self::CONFIG . ' isn\'t a file in the project: ' . ($file ?: '(none)');
            return null;
        }
        if (isset($vf['pattern']))
        {
            $pattern = (string)$vf['pattern'];
            if (strlen($pattern) > 300 || @preg_match(self::Regex($pattern), '') === false)
            {
                $problems[] = "The pattern for $file isn't a valid regular expression.";
                return null;
            }
            return ['file' => $file, 'kind' => 'regex', 'pattern' => $pattern];
        }
        $kind = str_ends_with($file, 'Cargo.toml') ? 'cargo' : 'json';
        return ['file' => $file, 'kind' => $kind];
    }

    /** What $f says the version is, or null. */
    public static function Read(string $root, array $f): ?string
    {
        $text = @file_get_contents("$root/{$f['file']}");
        if ($text === false)
            return null;
        $m = self::Find($text, $f);
        return $m === null ? null : $m[0];
    }

    /**
     * Writes $version into every version file (and the Cargo.lock beside a Cargo.toml). Only the version itself
     * changes: the rest of each file stays byte for byte. Returns the files it changed (relative paths).
     */
    public static function Write(string $root, array $recipe, string $version): array
    {
        if (!Version::Valid($version))
            throw new \InvalidArgumentException("$version isn't a version number (like 1.2.3).");
        $changes = [];
        foreach ($recipe['versionFiles'] as $f)
        {
            $text = (string)file_get_contents("$root/{$f['file']}");
            $m = self::Find($text, $f);
            if ($m === null)
                throw new \RuntimeException("No version found in {$f['file']}.");
            $changes[$f['file']] = substr_replace($text, $version, $m[1], strlen($m[0]));
            if ($f['kind'] === 'cargo')
            {
                $lock = ltrim(dirname($f['file']) === '.' ? 'Cargo.lock' : dirname($f['file']) . '/Cargo.lock', '/');
                $name = self::CargoPackage($text)['name'] ?? null;
                if ($name !== null && is_file("$root/$lock"))
                {
                    $lt = $changes[$lock] ?? (string)file_get_contents("$root/$lock");
                    $re = '/(\[\[package\]\]\s*\nname = "' . preg_quote($name, '/') . '"\s*\nversion = ")([^"]+)(")/';
                    if (preg_match($re, $lt))
                        $changes[$lock] = preg_replace($re, '${1}' . $version . '${3}', $lt, 1);
                }
            }
        }
        foreach ($changes as $file => $text)
        {
            $tmp = "$root/$file.xe-deploy.tmp";
            if (file_put_contents($tmp, $text) === false || !rename($tmp, "$root/$file"))
            {
                @unlink($tmp);
                throw new \RuntimeException("Couldn't write $file.");
            }
        }
        return array_keys($changes);
    }

    /** [version, byte offset] of the version inside $text, or null. */
    private static function Find(string $text, array $f): ?array
    {
        if ($f['kind'] === 'json')
        {
            $data = json_decode($text, true);
            if (!is_array($data) || !is_string($data['version'] ?? null))
                return null;
            // The top-level key: the first "version" whose value is that string, at the first level of nesting.
            $depth = 0;
            $len = strlen($text);
            for ($i = 0; $i < $len; $i++)
            {
                $ch = $text[$i];
                if ($ch === '"')
                {
                    $end = $i + 1;
                    while ($end < $len && $text[$end] !== '"')
                        $end += $text[$end] === '\\' ? 2 : 1;
                    $str = substr($text, $i + 1, $end - $i - 1);
                    if ($depth === 1 && $str === 'version' && preg_match('/\G\s*:\s*"/', $text, $m, 0, $end + 1))
                    {
                        $at = $end + 1 + strlen($m[0]);
                        $close = strpos($text, '"', $at);
                        if ($close !== false && substr($text, $at, $close - $at) === $data['version'])
                            return [$data['version'], $at];
                    }
                    $i = $end;
                }
                elseif ($ch === '{' || $ch === '[')
                    $depth++;
                elseif ($ch === '}' || $ch === ']')
                    $depth--;
            }
            return null;
        }
        if ($f['kind'] === 'cargo')
        {
            $p = self::CargoPackage($text);
            return $p === null ? null : [$p['version'], $p['at']];
        }
        if (!preg_match(self::Regex($f['pattern']), $text, $m, PREG_OFFSET_CAPTURE) || !isset($m[1]) || $m[1][1] < 0)
            return null;
        return [$m[1][0], $m[1][1]];
    }

    /** The [package] section's name and version (with the version's offset), or null. */
    private static function CargoPackage(string $toml): ?array
    {
        if (!preg_match('/^\[package\]\s*$/m', $toml, $m, PREG_OFFSET_CAPTURE))
            return null;
        $start = $m[0][1] + strlen($m[0][0]);
        $end = preg_match('/^\[/m', $toml, $n, PREG_OFFSET_CAPTURE, $start) ? $n[0][1] : strlen($toml);
        $section = substr($toml, $start, $end - $start);
        if (!preg_match('/^version\s*=\s*"([^"]+)"/m', $section, $v, PREG_OFFSET_CAPTURE))
            return null;
        $name = preg_match('/^name\s*=\s*"([^"]+)"/m', $section, $nm) ? $nm[1] : null;
        return ['name' => $name, 'version' => $v[1][0], 'at' => $start + $v[1][1]];
    }

    private static function Regex(string $pattern): string
    {
        return '#' . str_replace('#', '\#', $pattern) . '#m';
    }

    // endregion

    // region checks and the workflow

    private static function DetectChecks(string $root): array
    {
        $out = [];
        $composer = is_file("$root/composer.json") ? json_decode((string)file_get_contents("$root/composer.json"), true) : null;
        if (is_array($composer) && isset($composer['scripts']['test']))
            $out[] = ['label' => 'Tests (composer test)', 'argv' => ['composer', 'test'], 'cwd' => ''];
        foreach (array_filter(["$root/Cargo.toml", ...(glob("$root/*/Cargo.toml") ?: [])], 'is_file') as $toml)
        {
            $dir = trim(substr(dirname($toml), strlen($root)), '/');
            if (!in_array(explode('/', $dir)[0], ['vendor', 'target', 'node_modules'], true))
                $out[] = ['label' => 'Rust tests (cargo test' . ($dir !== '' ? " in $dir" : '') . ')', 'argv' => ['cargo', 'test', '--quiet'], 'cwd' => $dir];
        }
        $package = is_file("$root/package.json") ? json_decode((string)file_get_contents("$root/package.json"), true) : null;
        if (is_array($package) && isset($package['scripts']['test']))
            $out[] = ['label' => 'Tests (npm test)', 'argv' => ['npm', 'test'], 'cwd' => ''];
        // A project without a test script but with tests/run.php (Yellow Brick, Mirage Board).
        if ($out === [] && is_file("$root/tests/run.php"))
            $out[] = ['label' => 'Tests (php tests/run.php)', 'argv' => ['php', 'tests/run.php'], 'cwd' => ''];
        return $out;
    }

    /** The first workflow file whose steps run $words (e.g. `cargo test`), or null. */
    public static function RunsOnGitHub(string $root, array $words): ?string
    {
        $pattern = '/^\s*(-\s*)?run\s*:.*\b' . implode('\s+', array_map(fn($w) => preg_quote((string)$w, '/'), $words)) . '\b/m';
        $block = '/^\s*(-\s*)?run\s*:\s*[|>].*\R((?:\s{2,}.*\R?)+)/m';
        foreach (glob("$root/.github/workflows/*.y*ml") ?: [] as $file)
        {
            $text = (string)file_get_contents($file);
            if (preg_match($pattern, $text))
                return basename($file);
            if (preg_match_all($block, $text, $m))
                foreach ($m[2] as $body)
                    if (preg_match('/\b' . implode('\s+', array_map(fn($w) => preg_quote((string)$w, '/'), $words)) . '\b/', $body))
                        return basename($file);
        }
        return null;
    }

    /**
     * The GitHub Actions workflow that runs on a pushed tag, if any: its file, name, and the secrets and variables it
     * reads (a secret used as `secrets.X || …` has a fallback, so it's optional).
     */
    public static function Workflow(string $root): ?array
    {
        foreach (glob("$root/.github/workflows/*.y*ml") ?: [] as $file)
        {
            $text = (string)file_get_contents($file);
            if (!preg_match('/^\s*tags\s*:/m', $text) || !preg_match('/^\s*push\s*:/m', $text))
                continue;
            preg_match_all('/secrets\.([A-Za-z0-9_]+)(\s*\|\|)?/', $text, $s, PREG_SET_ORDER);
            $secrets = [];
            foreach ($s as $m)
                if (!in_array($m[1], self::BUILTIN_SECRETS, true))
                    $secrets[$m[1]] = ($secrets[$m[1]] ?? false) || empty($m[2]);
            preg_match_all('/vars\.([A-Za-z0-9_]+)/', $text, $v);
            return [
                'file' => basename($file),
                'name' => preg_match('/^name\s*:\s*(.+)$/m', $text, $n) ? trim($n[1], " \"'") : basename($file),
                'secrets' => array_map(fn($k, $req) => ['name' => $k, 'required' => $req], array_keys($secrets), $secrets),
                'vars' => array_values(array_unique($v[1])),
            ];
        }
        return null;
    }

    /** $rel stays inside $root (no .., no absolute paths). */
    private static function Inside(string $root, string $rel): bool
    {
        return $rel === '' || !preg_match('~(^/|(^|/)\.\.(/|$)|\\\\)~', $rel);
    }

    // endregion
}
