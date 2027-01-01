<?php

namespace XeDeploy;

/**
 * Releasing a project: Overview() = where it stands, Plan() = what a release of version X would do and what stands
 * in its way (it changes nothing but a `git fetch`), Steps() = the job that does it:
 *
 *   1. the checks (tests)           nothing is changed if one fails
 *   2. the version into its files   (bin/step.php bump), skipped when they already say it
 *   3. git commit "Release vX"      only those files
 *   4. git tag -a vX                the notes as its message
 *   5. git push origin <branch>, then the tag (a tag workflow on GitHub builds the release from here)
 *   6. no tag workflow + gh: gh release create
 *
 * Until step 5 everything is on this computer: Undo() takes the tag and the commit back. After a failed push,
 * PushSteps() tries steps 5–6 again.
 */
final class Release
{
    public const MAX_NOTES = 20000;

    /** Where a project stands, from this computer only (quick): for the list and the project page. */
    public static function Overview(string $root): array
    {
        $recipe = Recipe::For($root);
        $git = Git::Status($root, $recipe['tagPrefix']);
        $last = $git['lastTag']['version'] ?? null;
        // No file holds a version (a Composer library: Packagist reads the tags): the last tag is the version.
        $tagOnly = !$recipe['versionFiles'];
        $version = $tagOnly ? $last : Recipe::VersionOf($recipe);
        $since = array_values(array_filter($git['since'], fn($c) => !self::IsReleaseCommit($c['subject'])));
        return [
            'path' => $root,
            'name' => Projects::NameOf($root),
            'version' => $version,
            'tagOnly' => $tagOnly,
            'recipe' => $recipe,
            'disagree' => Recipe::Disagree($recipe),
            'git' => $git,
            'unreleased' => count($since),
            // The files say a newer version than the last tag: it was bumped and not released yet.
            'pendingVersion' => !$tagOnly && $version !== null && ($last === null || Version::Compare($version, $last) > 0) ? $version : null,
            'suggest' => self::Suggest($version, $last),
        ];
    }

    /**
     * The version a release would most likely be: the files' own if newer than the last tag, else the next patch
     * (0.1.0 when there's neither: a first release from tags only).
     */
    public static function Suggest(?string $version, ?string $last): array
    {
        $base = $last ?? $version ?? '0.0.0';
        $next = Version::Next($base);
        $default = $version !== null && ($last === null || Version::Compare($version, $last) > 0) ? $version : ($version === null && $last === null ? $next['minor'] : $next['patch']);
        return ['default' => $default, 'next' => $next, 'from' => $base];
    }

    /** Notes from the commits since the last release: one line each, release commits and merges left out. */
    public static function DraftNotes(array $commits): string
    {
        $lines = [];
        foreach (array_reverse($commits) as $c)
            if (!self::IsReleaseCommit($c['subject']) && !str_starts_with($c['subject'], 'Merge '))
                $lines[] = '- ' . $c['subject'];
        return implode("\n", array_slice($lines, -100));
    }

    public static function IsReleaseCommit(string $subject): bool
    {
        return (bool)preg_match('/^Release v?\d+\.\d+\.\d+/', $subject);
    }

    /**
     * What releasing $version would do, after a `git fetch` so "behind" and taken tags are current.
     * @return array{tag: string, version: string, checks: list<array{level: string, label: string, detail: string}>,
     *   ok: bool, bump: bool, files: list<string>, branch: ?string, tests: list<array>, workflow: ?array, repo: ?string}
     */
    /** A phpxe-desktop app's build.protect (none when unset), or null when it isn't one. */
    public static function Protect(string $root): ?string
    {
        if (!is_file("$root/phpxe-desktop.json"))
            return null;
        $m = json_decode((string)file_get_contents("$root/phpxe-desktop.json"), true);
        return is_array($m) ? (string)($m['build']['protect'] ?? 'none') : null;
    }

    public static function Plan(string $root, string $version, bool $fetch = true): array
    {
        $items = [];
        $add = function (string $level, string $label, string $detail = '') use (&$items) {
            $items[] = ['level' => $level, 'label' => $label, 'detail' => $detail];
        };
        $fetched = null;
        if ($fetch)
        {
            $r = Git::Run($root, ['fetch', '--tags', '--prune', 'origin'], 60);
            $fetched = $r['code'] === 0;
            if (!$fetched)
                $add('warn', 'Couldn\'t ask GitHub what\'s new', self::Short($r['out']));
        }
        $o = self::Overview($root);
        $recipe = $o['recipe'];
        $git = $o['git'];
        $tag = $recipe['tagPrefix'] . $version;

        foreach ($recipe['problems'] as $p)
            $add('error', 'The release recipe has a problem', $p);
        if ($o['tagOnly'])
            $add('ok', 'The version is the tag', 'No file holds a version (xe-deploy looks in phpxe-desktop.json, package.json, composer.json, Cargo.toml and src/Config.php, or what ' . Recipe::CONFIG . ' lists): like a Composer library, whose version Packagist reads from the tags. Only the tag is made.');
        else
            $add('ok', 'Version files', implode(', ', array_map(fn($f) => "{$f['file']} ({$f['version']})", $recipe['versionFiles'])));
        if ($o['disagree'])
            $add('warn', 'The version files disagree', 'They\'ll all say ' . $version . ': ' . implode(', ', array_map(fn($f) => "{$f['file']} says {$f['version']}", $o['disagree'])));

        $last = $git['lastTag'];
        if (!Version::Valid($version))
            $add('error', "$version isn't a version number", 'Like 1.2.3 (or 1.2.3-beta.1).');
        elseif ($last !== null && Version::Compare($version, $last['version']) <= 0)
            $add('error', "$version isn't newer than the last release", "The last one is {$last['name']}.");
        if (Version::Valid($version) && Git::TagExists($root, $tag))
            $add('error', "$tag already exists", 'Pick another version.');
        elseif (Version::Valid($version) && $fetched !== false && ($remote = Git::RemoteTag($root, $tag)) !== false)
            $add($remote === true ? 'error' : 'warn', $remote === true ? "$tag is already on GitHub" : "Couldn't check whether $tag is on GitHub");

        $branch = $recipe['branch'] ?? $git['defaultBranch'];
        if ($git['branch'] === null)
            $add('error', 'Not on a branch', 'Switch to ' . ($branch ?? 'the main branch') . ' first.');
        elseif ($branch !== null && $git['branch'] !== $branch)
            $add('error', "On the branch {$git['branch']}", "Releases are made from $branch: switch to it (or set \"branch\" in " . Recipe::CONFIG . ').');
        if ($git['changedCount'] > 0)
            $add('error', $git['changedCount'] . ' uncommitted ' . ($git['changedCount'] === 1 ? 'change' : 'changes'),
                'Commit or put them aside first: ' . implode(', ', array_slice(array_column($git['changed'], 'path'), 0, 8)) . ($git['changedCount'] > 8 ? ', …' : ''));
        if ($git['remote'] === null)
            $add('error', 'There\'s no origin to push to', 'Publish the repository on GitHub first.');
        elseif ($git['upstream'] === null)
            $add('warn', 'The branch doesn\'t track one on origin', 'It\'ll be pushed as origin/' . $git['branch'] . '.');
        elseif ($git['behind'] > 0)
            $add('error', "Behind origin by {$git['behind']} " . ($git['behind'] === 1 ? 'commit' : 'commits'), 'Pull first, so the release has them.');
        if ($git['ahead'] > 0)
            $add('ok', "{$git['ahead']} unpushed " . ($git['ahead'] === 1 ? 'commit' : 'commits'), 'They\'re pushed with the release.');
        if ($o['unreleased'] === 0 && $last !== null && $o['version'] === $last['version'])
            $add('warn', "Nothing new since {$last['name']}", 'The release would be the same code.');

        foreach ($recipe['checks'] as $t)
            if ($t['missing'])
                $add('warn', "{$t['argv'][0]} isn't installed here: {$t['label']} won't run",
                    $t['github'] !== null ? 'GitHub runs `' . implode(' ', array_slice($t['argv'], 0, 2)) . "` in {$t['github']} after the push: look there before telling anyone about the release."
                        : 'Nothing else runs them, so install it if you want them checked first.');
            elseif (($t['argv'][0] ?? '') === 'composer' && ($why = self::ComposerInstallReason(rtrim("$root/{$t['cwd']}", '/'))) !== null)
                $add('ok', "composer install runs before {$t['label']}", "Because $why.");

        $repo = $git['github'];
        $workflow = $recipe['workflow'];
        if ($workflow === null)
            $add('warn', 'No GitHub workflow builds releases from a tag',
                GitHub::SignedIn() && $repo ? 'xe-deploy will create the GitHub release itself, with your notes (no files attached).' : 'The tag is pushed; sign in with gh to have a GitHub release made too.');
        else
        {
            $add('ok', "GitHub builds the release: {$workflow['name']}", ".github/workflows/{$workflow['file']}");
            $secrets = $repo ? GitHub::Secrets($repo) : null;
            foreach ($workflow['secrets'] as $s)
            {
                if ($secrets === null)
                    continue;
                if (!in_array($s['name'], $secrets, true))
                    $add($s['name'] === 'PHPXE_SIGNING_KEY' ? 'error' : ($s['required'] ? 'warn' : 'ok'), ($s['required'] ? 'Missing secret ' : 'Optional secret not set: ') . $s['name'],
                        $s['name'] === 'PHPXE_SIGNING_KEY' ? 'The release would be unsigned, and xe-market won\'t install it: add it on the Keys page.' : 'The workflow reads it.');
                else
                    $add('ok', "Secret {$s['name']} is set");
            }
            if ($secrets === null && $workflow['secrets'])
                $add('warn', 'Couldn\'t see the repository\'s secrets', 'Sign in with gh (as someone who can change the repository) so xe-deploy can check ' . implode(', ', array_column($workflow['secrets'], 'name')) . '.');
        }
        $protect = self::Protect($root);
        if ($protect !== null && $workflow !== null)
            $add($protect === 'pack' ? 'ok' : 'error', $protect === 'pack' ? 'The code is packed' : "The code isn't packed (build.protect \"$protect\")",
                $protect === 'pack' ? 'One compressed phar: no PHP source is unpacked on people\'s computers.' : 'Releases carry their code packed: set "build": { "protect": "pack" } in phpxe-desktop.json (xe-market\'s default list installs nothing else).');
        $script = "$root/bin/release.sh";
        if ($workflow !== null && is_file($script) && !str_contains((string)file_get_contents($script), '-fetched-linux-'))
            $add('warn', 'bin/release.sh makes only the file with PHP inside',
                'Copy xe-deploy\'s bin/release.sh to make the fetched and system files too (smaller; xe-market lets people choose).');
        elseif ($workflow !== null && is_file($script) && !str_contains((string)file_get_contents($script), '-windows-'))
            $add('warn', 'bin/release.sh makes no Windows files',
                'Copy xe-deploy\'s bin/release.sh (and .github/workflows/release.yml) to release the app for Windows too.');
        $config = is_file("$root/" . Recipe::CONFIG) ? json_decode((string)file_get_contents("$root/" . Recipe::CONFIG), true) : null;
        foreach (is_array($config['builds'] ?? null) ? $config['builds'] : [] as $kind)
            if (!in_array($kind, ['bundled', 'fetched', 'system'], true))
                $add('error', 'Unknown kind in ' . Recipe::CONFIG . ' "builds": ' . (is_string($kind) ? $kind : json_encode($kind)), 'Each is bundled, fetched or system.');
        if (!GitHub::SignedIn())
            $add('warn', 'gh isn\'t signed in', 'Releases still work (git pushes with your own login), but xe-deploy can\'t see private repositories\' builds or add your notes to the release.');

        $files = self::Files($root, $recipe);
        $bump = !$o['tagOnly'] && ($o['version'] !== $version || $o['disagree']);
        if ($bump && Version::Valid($version))
            $add('ok', "The version becomes $version", implode(', ', $files));
        elseif (Version::Valid($version) && !$o['tagOnly'])
            $add('ok', "The files already say $version", 'Only the tag is made.');

        return [
            'tag' => $tag,
            'version' => $version,
            'checks' => $items,
            'ok' => !array_filter($items, fn($i) => $i['level'] === 'error'),
            'bump' => $bump,
            'files' => $files,
            'branch' => $git['branch'],
            'tests' => $recipe['checks'],
            'workflow' => $workflow,
            'repo' => $repo,
            'notes' => self::DraftNotes($git['since']),
            'head' => $git['head'],
        ];
    }

    /**
     * Why `composer install` has to run before this folder's Composer checks, or null when vendor/ is current: a
     * fresh clone has no vendor/ at all, and a checkout that pulled a merge or a phpxe update has a composer.lock
     * newer than what's installed (the tests can't load a package that isn't there, or they'd run against the old one).
     */
    public static function ComposerInstallReason(string $dir): ?string
    {
        $c = is_file("$dir/composer.json") ? json_decode((string)file_get_contents("$dir/composer.json"), true) : null;
        if (!is_array($c) || (empty($c['require']) && empty($c['require-dev'])))
            return null;
        if (!is_dir("$dir/vendor"))
            return 'there\'s no vendor/ folder yet';
        $lock = is_file("$dir/composer.lock") ? json_decode((string)file_get_contents("$dir/composer.lock"), true) : null;
        if (!is_array($lock))
            return null;
        $installed = is_file("$dir/vendor/composer/installed.json") ? json_decode((string)file_get_contents("$dir/vendor/composer/installed.json"), true) : null;
        $have = [];
        foreach ((array)($installed['packages'] ?? $installed ?? []) as $p)
            if (is_array($p) && isset($p['name']))
                $have[$p['name']] = self::PackageRef($p);
        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $p)
            if (is_array($p) && isset($p['name']) && ($have[$p['name']] ?? null) !== self::PackageRef($p))
                return 'vendor/ is behind composer.lock';
        return null;
    }

    /** What pins a package in composer.lock and installed.json: the commit it was taken from, else its version. */
    private static function PackageRef(array $p): string
    {
        return (string)($p['dist']['reference'] ?? $p['source']['reference'] ?? $p['version'] ?? '');
    }

    /** Whether `composer install` has to run before this folder's Composer checks (see ComposerInstallReason). */
    public static function NeedsComposerInstall(string $dir): bool
    {
        return self::ComposerInstallReason($dir) !== null;
    }

    /**
     * The job's steps for a plan that's ok. $tests = the ids of the checks to run; $notes = the tag's message (and
     * the release's notes). Throws when the plan isn't ok.
     */
    public static function Steps(string $root, array $plan, array $tests, string $notes, string $name): array
    {
        if (!$plan['ok'])
            throw new \InvalidArgumentException('Fix what the checks found first.');
        $notes = trim(mb_substr(str_replace("\r", '', $notes), 0, self::MAX_NOTES));
        $steps = [];
        foreach ($plan['tests'] as $t)
            if (in_array($t['id'], $tests, true) && empty($t['missing']))
            {
                $cwd = rtrim("$root/{$t['cwd']}", '/');
                if (($t['argv'][0] ?? '') === 'composer' && ($why = self::ComposerInstallReason($cwd)) !== null)
                    $steps[] = ['label' => "composer install ($why)", 'argv' => ['composer', 'install', '--no-interaction', '--no-progress'], 'cwd' => $cwd];
                $steps[] = ['label' => $t['label'], 'argv' => $t['argv'], 'cwd' => $cwd];
            }
        $tag = $plan['tag'];
        if ($plan['bump'])
        {
            $steps[] = ['label' => "Version → {$plan['version']}", 'argv' => Proc::Script(dirname(__DIR__) . '/bin/step.php', 'bump', $root, $plan['version']), 'cwd' => $root];
            $steps[] = ['label' => "git commit \"Release $tag\"", 'argv' => ['git', 'commit', '-m', "Release $tag", '--', ...$plan['files']], 'cwd' => $root];
        }
        $message = "$name $tag" . ($notes !== '' ? "\n\n$notes" : '');
        $steps[] = ['label' => "git tag $tag", 'argv' => ['git', 'tag', '-a', $tag, '-m', $message], 'cwd' => $root];
        return [...$steps, ...self::PushSteps($root, $plan['branch'], $tag, $plan['workflow'] === null ? $plan['repo'] : null, $notes, $name)];
    }

    /** Pushing the branch, then the tag (then, with no workflow, the GitHub release). */
    public static function PushSteps(string $root, string $branch, string $tag, ?string $createIn, string $notes, string $name): array
    {
        $steps = [
            ['label' => "git push origin $branch", 'argv' => ['git', 'push', 'origin', "HEAD:refs/heads/$branch"], 'cwd' => $root],
            ['label' => "git push origin $tag", 'argv' => ['git', 'push', 'origin', "refs/tags/$tag"], 'cwd' => $root],
        ];
        if ($createIn !== null && GitHub::SignedIn())
            $steps[] = ['label' => "GitHub release $tag", 'argv' => ['gh', 'release', 'create', $tag, '-R', $createIn, '--verify-tag', '--title', "$name $tag",
                ...(trim($notes) !== '' ? ['--notes', self::Marked($notes)] : ['--generate-notes'])], 'cwd' => $root];
        return $steps;
    }

    /** What's left of a release on this computer and on GitHub: for Undo / Push again after a failed job. */
    public static function State(string $root, string $tag, ?string $startHead): array
    {
        $local = Git::TagExists($root, $tag);
        $remote = Git::RemoteTag($root, $tag);
        $subject = Git::Out($root, ['log', '-1', '--format=%s']);
        $head = Git::Out($root, ['rev-parse', '--short', 'HEAD']);
        // Only the one commit the release made: HEAD is "Release <tag>" and sits straight on the commit it started from.
        $parent = Git::Out($root, ['rev-parse', '--short', 'HEAD~1']);
        $committed = $startHead !== null && $head !== $startHead && $subject === "Release $tag"
            && $parent !== null && str_starts_with((string)Git::Out($root, ['rev-parse', 'HEAD~1']), (string)Git::Out($root, ['rev-parse', $startHead]));
        return [
            'tagLocal' => $local,
            'tagRemote' => $remote,
            'committed' => $committed,
            'canUndo' => $remote === false && ($local || $committed),
            // Pushing again is safe even when GitHub can't be asked: git push just fails again.
            'canPush' => $local && $remote !== true,
        ];
    }

    /** Takes back a release that never reached GitHub: deletes the local tag, and undoes its "Release" commit. */
    public static function Undo(string $root, string $tag, ?string $startHead): array
    {
        $state = self::State($root, $tag, $startHead);
        if ($state['tagRemote'] !== false)
            throw new \InvalidArgumentException($state['tagRemote'] ? "$tag is on GitHub already: release a new version instead." : 'Couldn\'t ask GitHub whether the tag is there: try again when you\'re online.');
        $done = [];
        if ($state['tagLocal'])
        {
            Git::Run($root, ['tag', '-d', $tag]);
            $done[] = "deleted the tag $tag";
        }
        if ($state['committed'])
        {
            $head = (string)Git::Out($root, ['rev-parse', 'HEAD']);
            if (Git::Pushed($root, $head))
                throw new \InvalidArgumentException('The release commit is on GitHub already, so it stays.');
            $r = Git::Run($root, ['reset', '--keep', $startHead]);
            if ($r['code'] !== 0)
                throw new \RuntimeException('Couldn\'t undo the commit: ' . self::Short($r['out']));
            $done[] = 'undid the "Release ' . $tag . '" commit (the version files are back too)';
        }
        return $done;
    }

    /** Around the notes in a release's text: xe-market shows what's between them as the version's changes. */
    public const NOTES_START = '<!-- changes -->';
    public const NOTES_END = '<!-- /changes -->';

    /** $notes marked for xe-market ('' stays ''). */
    public static function Marked(string $notes): string
    {
        $notes = trim($notes);
        return $notes === '' ? '' : self::NOTES_START . "\n" . $notes . "\n" . self::NOTES_END;
    }

    /**
     * Puts $notes at the top of the GitHub release's text (the workflow writes its own: download help and the
     * generated list of changes), marked (`Marked`) so xe-market shows them as the version's changes. Needs gh.
     * Returns false when the release isn't there yet.
     */
    public static function AddNotes(string $repo, string $tag, string $notes): bool
    {
        $notes = trim($notes);
        if ($notes === '' || !GitHub::SignedIn())
            return false;
        $r = Proc::Run(['gh', 'release', 'view', $tag, '-R', $repo, '--json', 'body'], null, 30);
        if ($r['code'] !== 0)
            return false;
        $body = (string)(json_decode($r['out'], true)['body'] ?? '');
        if (str_contains($body, self::NOTES_START))
            return true;
        $e = Proc::Run(['gh', 'release', 'edit', $tag, '-R', $repo, '--notes', self::Marked($notes) . "\n\n" . $body], null, 30);
        return $e['code'] === 0;
    }

    /** The files a version bump changes: the version files, and a Cargo.lock beside a Cargo.toml. */
    public static function Files(string $root, array $recipe): array
    {
        $files = [];
        foreach ($recipe['versionFiles'] as $f)
        {
            $files[] = $f['file'];
            if ($f['kind'] === 'cargo')
            {
                $lock = ltrim((dirname($f['file']) === '.' ? '' : dirname($f['file']) . '/') . 'Cargo.lock', '/');
                // Only a lock file git tracks (some projects ignore theirs).
                if (is_file("$root/$lock") && trim((string)Git::Out($root, ['ls-files', '--', $lock])) !== '')
                    $files[] = $lock;
            }
        }
        return array_values(array_unique($files));
    }

    private static function Short(string $out): string
    {
        return mb_substr(trim($out), 0, 400);
    }
}
