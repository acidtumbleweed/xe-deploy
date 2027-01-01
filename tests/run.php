<?php

// xe-deploy's tests: php tests/run.php (composer test). Real git repositories in a temp folder, with a bare one as
// "origin"; GitHub is a fake (GitHub::$api). HOME points at the temp folder (git's global config is written there).

require __DIR__ . '/../vendor/autoload.php';

use XeDeploy\{Batch, GitHub, Git, Jobs, Keys, Projects, Recipe, Release, Settings, Version, Widget};
use Phpxe\Desktop\Places;

$tmp = sys_get_temp_dir() . '/xe-deploy-tests-' . getmypid();
@mkdir($tmp, 0700, true);
putenv("HOME=$tmp");
$_ENV['HOME'] = $tmp;
putenv('GIT_CONFIG_NOSYSTEM=1');
putenv('COMPOSER_ALLOW_SUPERUSER=1');     // the project's own "composer test" check, when the tests run as root
// On Windows the library reads the profile folders, not HOME/XDG_*: those under $tmp too, and never this computer's.
if (Places::IsWindows())
    foreach (['USERPROFILE' => "$tmp", 'APPDATA' => "$tmp/AppData/Roaming", 'LOCALAPPDATA' => "$tmp/AppData/Local", 'ProgramData' => "$tmp/ProgramData", 'ProgramFiles' => "$tmp/Program Files"] as $k => $v)
        putenv("$k=$v");
if (!str_starts_with(Places::ToolConfig(), $tmp) || !str_starts_with(Places::AppsDir(), $tmp))
{
    fwrite(STDERR, 'The tests would touch this computer\'s own phpxe-desktop folders (' . Places::ToolConfig() . "): stopping.\n");
    exit(2);
}
foreach (['user.name' => 'Test', 'user.email' => 'test@example.invalid', 'init.defaultBranch' => 'main', 'tag.gpgSign' => 'false', 'commit.gpgSign' => 'false'] as $k => $v)
    sh(['git', 'config', '--global', $k, $v], $tmp);

$failed = 0;
$passed = 0;
$skipped = 0;
function test(string $name, callable $fn): void
{
    global $failed, $passed;
    try
    {
        $fn();
        $passed++;
        echo "✓ $name\n";
    }
    catch (\Throwable $e)
    {
        $failed++;
        echo "✗ $name\n    " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function ok(bool $c, string $what): void
{
    if (!$c)
        throw new \RuntimeException($what);
}

/** A test that needs a POSIX shell or Linux's layout: run on Linux, noted and left out on Windows. */
function linux_test(string $name, callable $fn): void
{
    global $skipped;
    if (Places::IsWindows())
    {
        $skipped++;
        echo "- $name (Linux only)\n";
        return;
    }
    test($name, $fn);
}

/** Removes a folder and everything in it (there's no rm -rf on Windows). */
function rm_rf(string $path): void
{
    if (is_link($path) || is_file($path))
    {
        @unlink($path);
        return;
    }
    if (!is_dir($path))
        return;
    foreach (scandir($path) ?: [] as $n)
        if ($n !== '.' && $n !== '..')
            rm_rf("$path/$n");
    @rmdir($path);
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new \RuntimeException(($what ? "$what: " : '') . 'wanted ' . json_encode($want) . ', got ' . json_encode($got));
}
function sh(array $argv, string $cwd): string
{
    $r = XeDeploy\Proc::Run($argv, $cwd, 60, ['GIT_CONFIG_NOSYSTEM' => '1']);
    if ($r['code'] !== 0)
        throw new \RuntimeException(implode(' ', $argv) . ": {$r['out']}");
    return $r['out'];
}
function labels(array $plan, string $level): array
{
    return array_column(array_filter($plan['checks'], fn($c) => $c['level'] === $level), 'label');
}

/** A project like xe-developer's apps: phpxe-desktop.json + a Rust crate + a test script, pushed to a bare origin. */
function project(string $name, array $extra = []): string
{
    global $tmp;
    $origin = "$tmp/origins/$name.git";
    $root = "$tmp/work/$name";
    @mkdir(dirname($origin), 0700, true);
    @mkdir("$root/launcher", 0700, true);
    sh(['git', 'init', '--bare', '-q', $origin], $tmp);
    file_put_contents("$root/phpxe-desktop.json", "{\n    \"id\": \"com.example.$name\",\n    \"name\": \"$name\",\n    \"php\": { \"version\": \">=8.2\" },\n    \"version\": \"0.1.0\",\n    \"window\": { \"width\": 800 },\n    \"build\": { \"protect\": \"pack\" }\n}\n");
    file_put_contents("$root/launcher/Cargo.toml", "[package]\nname = \"$name-launcher\"\nversion = \"0.1.0\"\nedition = \"2021\"\n\n[dependencies]\nserde = { version = \"1\" }\n");
    file_put_contents("$root/launcher/Cargo.lock", "version = 3\n\n[[package]]\nname = \"serde\"\nversion = \"1.0.0\"\n\n[[package]]\nname = \"$name-launcher\"\nversion = \"0.1.0\"\n");
    file_put_contents("$root/composer.json", json_encode(['name' => "example/$name", 'scripts' => ['test' => 'php tests/ok.php']], JSON_PRETTY_PRINT) . "\n");
    @mkdir("$root/tests");
    file_put_contents("$root/tests/ok.php", "<?php echo \"tests ran\\n\";\n");
    @mkdir("$root/.github/workflows", 0700, true);
    file_put_contents("$root/.github/workflows/release.yml", "name: Release\non:\n  push:\n    tags: [\"v*\"]\njobs:\n  build:\n    env:\n      GH_TOKEN: \${{ secrets.PHPXE_DESKTOP_TOKEN || github.token }}\n      KEY: \${{ secrets.PHPXE_SIGNING_KEY }}\n      E: \${{ vars.PHPXE_SIGNING_ENDORSEMENTS }}\n      T: \${{ secrets.GITHUB_TOKEN }}\n");
    foreach ($extra as $file => $content)
        file_put_contents("$root/$file", $content);
    sh(['git', 'init', '-q', '-b', 'main'], $root);
    sh(['git', 'add', '-A'], $root);
    sh(['git', 'commit', '-qm', 'First'], $root);
    // origin is a github.com address (what xe-deploy reads), which git sends to the bare repository here.
    sh(['git', 'remote', 'add', 'origin', "https://github.com/example/$name.git"], $root);
    sh(['git', 'config', '--global', "url.$origin.insteadOf", "https://github.com/example/$name.git"], $tmp);
    sh(['git', 'push', '-q', '-u', 'origin', 'main'], $root);
    sh(['git', 'tag', '-a', 'v0.1.0', '-m', 'First release'], $root);
    sh(['git', 'push', '-q', 'origin', 'v0.1.0'], $root);
    file_put_contents("$root/README.md", "# $name\n");
    sh(['git', 'add', 'README.md'], $root);
    sh(['git', 'commit', '-qm', 'Add a README'], $root);
    sh(['git', 'push', '-q'], $root);
    return $root;
}

/** Runs a job to its end (the real runner, bin/job.php) and returns it. */
function runJob(Jobs $jobs, array $steps): array
{
    $id = $jobs->Start('test', $steps, ['kind' => 'release']);
    for ($i = 0; $i < 600; $i++)
    {
        $job = $jobs->Get($id);
        if ($job['state'] !== 'running')
            return $jobs->Get($id, 0);
        usleep(100000);
    }
    throw new \RuntimeException('The job never finished.');
}

// A GitHub that knows one secret.
$secrets = ['PHPXE_SIGNING_KEY'];
GitHub::$api = function (string $path) use (&$secrets) {
    if (str_ends_with($path, '/actions/secrets?per_page=100'))
        return ['secrets' => array_map(fn($n) => ['name' => $n], $secrets)];
    if (str_contains($path, '/actions/variables'))
        return ['variables' => []];
    if (str_contains($path, '/releases'))
        return [['tag_name' => 'v0.1.0', 'name' => 'x v0.1.0', 'published_at' => '2026-12-01T10:00:00Z', 'html_url' => 'https://github.com/o/r/releases/tag/v0.1.0', 'assets' => [['name' => 'x-linux-x86_64', 'size' => 10, 'download_count' => 3]]]];
    if (str_contains($path, '/actions/runs'))
        return ['workflow_runs' => [['id' => 5, 'name' => 'Release', 'head_branch' => 'v0.1.0', 'event' => 'push', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => 'https://github.com/o/r/actions/runs/5', 'head_sha' => 'abcdef1234']]];
    return null;
};
$jobs = new Jobs("$tmp/jobs");

linux_test('programs started from a desktop menu still find cargo in ~/.cargo/bin', function () use ($tmp, $jobs) {
    $bin = "$tmp/.cargo/bin";
    @mkdir($bin, 0755, true);
    file_put_contents("$bin/cargo", "#!/bin/sh\necho cargo 1.99.0\n");
    chmod("$bin/cargo", 0755);
    $old = getenv('PATH');
    putenv('PATH=/usr/bin:/bin');
    try
    {
        ok(in_array($bin, explode(':', XeDeploy\Proc::Env()['PATH']), true), 'cargo\'s folder is on the PATH');
        ok(XeDeploy\Proc::Which('cargo') === "$bin/cargo", 'Which finds cargo');
        $r = XeDeploy\Proc::Run(['cargo', '--version']);
        ok($r['code'] === 0 && str_contains($r['out'], 'cargo 1.99.0'), 'cargo runs: ' . json_encode($r));
        $job = $jobs->Start('cargo', [['label' => 'Rust tests', 'argv' => ['cargo', '--version']]]);
        for ($i = 0; $i < 100 && ($jobs->Get($job)['exit'] ?? null) === null; $i++)
            usleep(100000);
        $got = $jobs->Get($job);
        ok(($got['exit']['code'] ?? null) === 0 && str_contains($got['log'] ?? '', 'cargo 1.99.0'), 'a release step runs cargo: ' . json_encode($got));
        $job = $jobs->Start('missing', [['label' => 'nothing', 'argv' => ['no-such-tool-xd', '--version']]]);
        for ($i = 0; $i < 100 && ($jobs->Get($job)['exit'] ?? null) === null; $i++)
            usleep(100000);
        $log = $jobs->Get($job)['log'] ?? '';
        ok(str_contains($log, "Looked for it in:") && str_contains($log, $bin), 'a missing program names the folders searched: ' . $log);
        ok(!in_array("$tmp/go/bin", explode(':', XeDeploy\Proc::Env()['PATH']), true), 'missing folders stay off');
    }
    finally
    {
        putenv("PATH=$old");
        unlink("$bin/cargo");
    }
});

test('versions compare and bump like semantic versions', function () {
    ok(Version::Compare('0.10.0', '0.9.9') > 0, '0.10 > 0.9');
    ok(Version::Compare('1.0.0-rc.1', '1.0.0') < 0, 'a pre-release comes first');
    ok(Version::Compare('1.0.0-beta.2', '1.0.0-beta.10') < 0, 'pre-release numbers');
    same(['patch' => '0.3.2', 'minor' => '0.4.0', 'major' => '1.0.0'], Version::Next('0.3.1'));
    same('1.0.0', Version::Bump('1.0.0-rc.1', 'patch'), 'a pre-release becomes its release');
    ok(!Version::Valid('1.2') && !Version::Valid('v1.2.3') && !Version::Valid('01.2.3'), 'invalid ones');
});

test('the recipe finds the version files, checks and the tag workflow', function () {
    $root = project('alpha');
    $r = Recipe::For($root);
    same(['phpxe-desktop.json', 'launcher/Cargo.toml'], array_column($r['versionFiles'], 'file'));
    same('0.1.0', Recipe::VersionOf($r));
    same(['composer', 'test'], $r['checks'][0]['argv']);
    same('launcher', $r['checks'][1]['cwd']);
    same('Release', $r['workflow']['name']);
    same([['name' => 'PHPXE_DESKTOP_TOKEN', 'required' => false], ['name' => 'PHPXE_SIGNING_KEY', 'required' => true]], $r['workflow']['secrets'], 'GITHUB_TOKEN is GitHub\'s own; a || fallback is optional');
    same(['PHPXE_SIGNING_ENDORSEMENTS'], $r['workflow']['vars']);
    same([], $r['problems']);
});

test('writing a version changes only the version, and the Cargo.lock entry', function () {
    $root = project('beta');
    $before = file_get_contents("$root/phpxe-desktop.json");
    $files = Recipe::Write($root, Recipe::For($root), '0.2.0');
    same(['phpxe-desktop.json', 'launcher/Cargo.toml', 'launcher/Cargo.lock'], $files);
    same(str_replace('"version": "0.1.0"', '"version": "0.2.0"', $before), file_get_contents("$root/phpxe-desktop.json"), 'the nested php.version stays');
    ok(str_contains(file_get_contents("$root/launcher/Cargo.toml"), "version = \"0.2.0\"\nedition"), 'Cargo.toml');
    ok(str_contains(file_get_contents("$root/launcher/Cargo.toml"), 'serde = { version = "1" }'), 'a dependency\'s version stays');
    $lock = file_get_contents("$root/launcher/Cargo.lock");
    ok(str_contains($lock, "name = \"beta-launcher\"\nversion = \"0.2.0\"") && str_contains($lock, "name = \"serde\"\nversion = \"1.0.0\""), 'only our crate in the lock');
    same('0.2.0', Recipe::VersionOf(Recipe::For($root)));
});

test('xe-deploy.json adds a version file by pattern and replaces the checks', function () {
    $root = project('gamma', [
        'VERSION.php' => "<?php\nconst APP_VERSION = '0.1.0';\n",
        'xe-deploy.json' => json_encode(['versionFiles' => [['file' => 'VERSION.php', 'pattern' => "APP_VERSION = '([^']+)'"], ['file' => '../outside.json']], 'checks' => [['label' => 'Lint', 'run' => 'php -l VERSION.php']], 'tagPrefix' => 'release-']),
    ]);
    $r = Recipe::For($root);
    same(['phpxe-desktop.json', 'launcher/Cargo.toml', 'VERSION.php'], array_column($r['versionFiles'], 'file'));
    same([['label' => 'Lint', 'argv' => ['php', '-l', 'VERSION.php'], 'cwd' => '', 'id' => 'c0', 'missing' => false, 'github' => null]], $r['checks']);
    same('release-', $r['tagPrefix']);
    same(1, count($r['problems']), 'a path outside the project is refused');
    Recipe::Write($root, $r, '1.0.0');
    same("<?php\nconst APP_VERSION = '1.0.0';\n", file_get_contents("$root/VERSION.php"));
});

test('a check whose program isn\'t installed is left out, and GitHub\'s run of it is named', function () {
    $root = project('omicron', [
        'xe-deploy.json' => json_encode(['checks' => [['label' => 'Rusty', 'run' => 'no-such-tool-xd test', 'cwd' => 'launcher'], ['label' => 'Other', 'run' => 'no-other-tool-xd check'], ['label' => 'Lint', 'run' => 'php -l phpxe-desktop.json']]]),
        '.github/workflows/ci.yml' => "name: CI\non:\n  push:\njobs:\n  t:\n    steps:\n      - working-directory: launcher\n        run: |\n          echo hi\n          no-such-tool-xd test --quiet\n",
    ]);
    $r = Recipe::For($root);
    same([true, true, false], array_column($r['checks'], 'missing'));
    same(['ci.yml', null, null], array_column($r['checks'], 'github'));
    $p = Release::Plan($root, '0.2.0');
    ok(in_array("no-such-tool-xd isn't installed here: Rusty won't run", labels($p, 'warn'), true), 'warned: ' . json_encode(labels($p, 'warn')));
    ok($p['ok'], 'still releasable: ' . json_encode(labels($p, 'error')));
    $steps = Release::Steps($root, $p, ['c0', 'c1', 'c2'], '', 'Epsilon');
    same(['Lint'], array_values(array_intersect(array_column($steps, 'label'), ['Rusty', 'Other', 'Lint'])), 'only the runnable check is a step');
});

test('xepress\'s Config::VERSION is found', function () {
    global $tmp;
    $root = "$tmp/work/xepress-like";
    @mkdir("$root/src", 0700, true);
    file_put_contents("$root/src/Config.php", "<?php\nfinal class Config\n{\n    public const VERSION = '0.3.1';\n}\n");
    $r = Recipe::For($root);
    same('0.3.1', Recipe::VersionOf($r));
    same('src/Config.php', $r['versionFiles'][0]['file']);
});

test('the plan finds what stands in the way', function () {
    global $secrets;
    $root = project('delta');
    $p = Release::Plan($root, '0.2.0');
    ok($p['ok'], 'a clean project is ready: ' . json_encode(labels($p, 'error')));
    same('v0.2.0', $p['tag']);
    same('- Add a README', $p['notes']);
    ok(in_array('Secret PHPXE_SIGNING_KEY is set', labels($p, 'ok'), true), 'the secret is there');
    ok(in_array('Optional secret not set: PHPXE_DESKTOP_TOKEN', labels($p, 'ok'), true), 'an optional one only says so');

    $secrets = [];
    ok(in_array('Missing secret PHPXE_SIGNING_KEY', labels(Release::Plan($root, '0.2.0'), 'error'), true), 'a missing signing key stops it (the release would be unsigned)');
    $secrets = ['PHPXE_SIGNING_KEY'];
    ok(in_array('The code is packed', labels($p, 'ok'), true), 'packed');
    $m = file_get_contents("$root/phpxe-desktop.json");
    file_put_contents("$root/phpxe-desktop.json", str_replace('"pack"', '"strip"', $m));
    sh(['git', 'commit', '-qam', 'Strip only'], $root);
    ok(in_array('The code isn\'t packed (build.protect "strip")', labels(Release::Plan($root, '0.2.0'), 'error'), true), 'unpacked stops it');
    sh(['git', 'reset', '-q', '--hard', 'HEAD~1'], $root);
    @mkdir("$root/bin");
    file_put_contents("$root/bin/release.sh", "#!/bin/bash\nout=dist/\$cmd-linux-\$arch\n");
    file_put_contents("$root/xe-deploy.json", json_encode(['builds' => ['bundled', 'shared']]));
    sh(['git', 'add', '-A'], $root);
    sh(['git', 'commit', '-qm', 'Old release script'], $root);
    $p = Release::Plan($root, '0.2.0');
    ok(in_array('bin/release.sh makes only the file with PHP inside', labels($p, 'warn'), true), 'an old single-kind release.sh is pointed out');
    ok(in_array('Unknown kind in xe-deploy.json "builds": shared', labels($p, 'error'), true), 'an unknown kind of build stops it');
    file_put_contents("$root/bin/release.sh", "#!/bin/bash\nout=dist/\$cmd-fetched-linux-\$arch\n");
    file_put_contents("$root/xe-deploy.json", json_encode(['builds' => ['bundled', 'fetched']]));
    sh(['git', 'commit', '-qam', 'New release script'], $root);
    $p = Release::Plan($root, '0.2.0');
    ok(!in_array('bin/release.sh makes only the file with PHP inside', labels($p, 'warn'), true) && !array_filter(labels($p, 'error'), fn($l) => str_starts_with($l, 'Unknown kind')), 'a release.sh making every kind is fine');
    sh(['git', 'reset', '-q', '--hard', 'HEAD~2'], $root);

    ok(in_array("0.1.0 isn't newer than the last release", labels(Release::Plan($root, '0.1.0'), 'error'), true), 'not newer');
    ok(in_array("1.2 isn't a version number", labels(Release::Plan($root, '1.2'), 'error'), true), 'not a version');

    file_put_contents("$root/README.md", "changed\n");
    ok(in_array('1 uncommitted change', labels(Release::Plan($root, '0.2.0'), 'error'), true), 'uncommitted');
    sh(['git', 'checkout', '--', 'README.md'], $root);

    sh(['git', 'switch', '-qc', 'feature'], $root);
    ok(in_array('On the branch feature', labels(Release::Plan($root, '0.2.0'), 'error'), true), 'another branch');
    sh(['git', 'switch', '-q', 'main'], $root);

    // Someone else pushed: the fetch inside Plan() sees it.
    global $tmp;
    $other = "$tmp/work/delta-other";
    sh(['git', 'clone', '-q', 'https://github.com/example/delta.git', $other], $tmp);
    file_put_contents("$other/NEW", "x\n");
    sh(['git', 'add', 'NEW'], $other);
    sh(['git', 'commit', '-qm', 'From elsewhere'], $other);
    sh(['git', 'push', '-q'], $other);
    ok(in_array('Behind origin by 1 commit', labels(Release::Plan($root, '0.2.0'), 'error'), true), 'behind');
    sh(['git', 'pull', '-q'], $root);

    // A tag someone else pushed.
    sh(['git', 'tag', 'v0.2.0'], $other);
    sh(['git', 'push', '-q', 'origin', 'v0.2.0'], $other);
    ok(in_array('v0.2.0 already exists', labels(Release::Plan($root, '0.2.0'), 'error'), true), 'the fetch brought the taken tag');
});

test('a release bumps, commits, tags and pushes', function () use ($jobs) {
    global $tmp;
    $root = project('epsilon');
    $plan = Release::Plan($root, '0.2.0');
    $steps = Release::Steps($root, $plan, ['c0'], "- Add a README\n- Faster", 'epsilon');
    same(['Tests (composer test)', 'Version → 0.2.0', 'git commit "Release v0.2.0"', 'git tag v0.2.0', 'git push origin main', 'git push origin v0.2.0'], array_column($steps, 'label'));
    $job = runJob($jobs, $steps);
    same('ok', $job['state'], $job['log']);
    ok(str_contains($job['log'], 'tests ran'), 'the tests ran');
    $origin = "$tmp/origins/epsilon.git";
    same('Release v0.2.0', trim(sh(['git', 'log', '-1', '--format=%s', 'main'], $origin)));
    same("epsilon v0.2.0\n\n- Add a README\n- Faster", trim(sh(['git', 'tag', '-l', '--format=%(contents)', 'v0.2.0'], $origin)));
    $changed = trim(sh(['git', 'show', '--name-only', '--format=', 'main'], $origin));
    same("launcher/Cargo.lock\nlauncher/Cargo.toml\nphpxe-desktop.json", $changed, 'only the version files');
    $o = Release::Overview($root);
    same('0.2.0', $o['version']);
    same('v0.2.0', $o['git']['lastTag']['name']);
    same(0, $o['unreleased'], 'the release commit doesn\'t count');
    same('0.2.1', $o['suggest']['default']);
});

test('a version already in the files is only tagged', function () use ($jobs) {
    $root = project('zeta');
    Recipe::Write($root, Recipe::For($root), '0.3.0');
    sh(['git', 'commit', '-qam', 'Version 0.3.0'], $root);
    $o = Release::Overview($root);
    same('0.3.0', $o['pendingVersion']);
    same('0.3.0', $o['suggest']['default']);
    $plan = Release::Plan($root, '0.3.0');
    same(false, $plan['bump']);
    same(['git tag v0.3.0', 'git push origin main', 'git push origin v0.3.0'], array_column(Release::Steps($root, $plan, [], '', 'zeta'), 'label'));
});

test('a library whose version is only its tags gets a tag, no commit', function () use ($jobs) {
    global $tmp;
    // Like phpxe: composer.json without a version, no phpxe-desktop.json, no tags yet.
    $origin = "$tmp/origins/libby.git";
    $root = "$tmp/work/libby";
    @mkdir("$root/tests", 0700, true);
    sh(['git', 'init', '--bare', '-q', $origin], $tmp);
    file_put_contents("$root/composer.json", json_encode(['name' => 'example/libby', 'type' => 'library', 'scripts' => ['test' => 'php tests/ok.php']], JSON_PRETTY_PRINT) . "\n");
    file_put_contents("$root/tests/ok.php", "<?php echo \"tests ran\\n\";\n");
    sh(['git', 'init', '-q', '-b', 'main'], $root);
    sh(['git', 'add', '-A'], $root);
    sh(['git', 'commit', '-qm', 'First'], $root);
    sh(['git', 'remote', 'add', 'origin', 'https://github.com/example/libby.git'], $root);
    sh(['git', 'config', '--global', "url.$origin.insteadOf", 'https://github.com/example/libby.git'], $tmp);
    sh(['git', 'push', '-q', '-u', 'origin', 'main'], $root);
    $o = Release::Overview($root);
    same(true, $o['tagOnly']);
    same(null, $o['version']);
    same(null, $o['pendingVersion']);
    same('0.1.0', $o['suggest']['default'], 'a first release from tags only');
    $plan = Release::Plan($root, '0.1.0');
    same([], labels($plan, 'error'), 'nothing in the way');
    ok(in_array('The version is the tag', labels($plan, 'ok'), true), 'it says the tag is the version');
    same(false, $plan['bump']);
    same([], $plan['files']);
    $steps = Release::Steps($root, $plan, ['c0'], '- First', 'libby');
    // (no tag workflow: signed in with gh, a last step makes the GitHub release)
    same(['Tests (composer test)', 'git tag v0.1.0', 'git push origin main', 'git push origin v0.1.0'], array_slice(array_column($steps, 'label'), 0, 4));
    $steps = array_slice($steps, 0, 4);
    same('ok', runJob($jobs, $steps)['state']);
    same('v0.1.0', trim(sh(['git', 'tag', '-l'], $origin)));
    same('First', trim(sh(['git', 'log', '-1', '--format=%s', 'main'], $origin)), 'no release commit');
    $o = Release::Overview($root);
    same('0.1.0', $o['version'], 'the last tag is the version');
    same('0.1.1', $o['suggest']['default']);
    ok(in_array('Nothing new since v0.1.0', labels(Release::Plan($root, '0.1.1'), 'warn'), true), 'nothing new');
});

test('a fresh clone gets its composer packages before the tests', function () use ($tmp) {
    $dir = "$tmp/fresh";
    @mkdir($dir, 0700, true);
    file_put_contents("$dir/composer.json", json_encode(['require' => ['php' => '>=8.2'], 'scripts' => ['test' => 'php -v']]));
    ok(Release::NeedsComposerInstall($dir), 'no vendor/');
    $plan = ['ok' => true, 'tag' => 'v1.0.0', 'bump' => false, 'tests' => [['id' => 't', 'label' => 'Tests (composer test)', 'argv' => ['composer', 'test'], 'cwd' => '']]];
    $steps = Release::Steps($dir, $plan + ['version' => '1.0.0', 'files' => [], 'branch' => 'main', 'repo' => null, 'workflow' => null], ['t'], '', 'fresh');
    same(['composer', 'install', '--no-interaction', '--no-progress'], $steps[0]['argv']);
    same(['composer', 'test'], $steps[1]['argv']);
    mkdir("$dir/vendor");
    ok(!Release::NeedsComposerInstall($dir), 'with vendor/');
    // A pulled merge or a phpxe update moved composer.lock on: vendor/ has the old packages, or lacks the new one.
    $pkg = fn(string $ref) => ['name' => 'acme/lib', 'version' => 'dev-main', 'source' => ['reference' => $ref], 'dist' => ['reference' => $ref]];
    file_put_contents("$dir/composer.lock", json_encode(['packages' => [$pkg('aaa')], 'packages-dev' => []]));
    same('vendor/ is behind composer.lock', Release::ComposerInstallReason($dir), 'a lock but nothing installed');
    mkdir("$dir/vendor/composer");
    file_put_contents("$dir/vendor/composer/installed.json", json_encode(['packages' => [$pkg('aaa')], 'dev' => true]));
    ok(!Release::NeedsComposerInstall($dir), 'installed what the lock says');
    file_put_contents("$dir/composer.lock", json_encode(['packages' => [$pkg('bbb')], 'packages-dev' => []]));
    same('vendor/ is behind composer.lock', Release::ComposerInstallReason($dir), 'the lock moved to another commit');
    file_put_contents("$dir/composer.lock", json_encode(['packages' => [$pkg('aaa')], 'packages-dev' => [['name' => 'acme/test', 'version' => '1.0.0']]]));
    same('vendor/ is behind composer.lock', Release::ComposerInstallReason($dir), 'a new package');
    $steps = Release::Steps($dir, $plan + ['version' => '1.0.0', 'files' => [], 'branch' => 'main', 'repo' => null, 'workflow' => null], ['t'], '', 'fresh');
    same('composer install (vendor/ is behind composer.lock)', $steps[0]['label']);
    unlink("$dir/composer.lock");
    unlink("$dir/vendor/composer/installed.json");
    rmdir("$dir/vendor/composer");
    file_put_contents("$dir/composer.json", json_encode(['scripts' => ['test' => 'php -v']]));
    rmdir("$dir/vendor");
    ok(!Release::NeedsComposerInstall($dir), 'nothing to install');
});

test('a failed check changes nothing', function () use ($jobs) {
    $root = project('eta', ['tests/ok.php' => "<?php echo \"a test failed\\n\"; exit(1);\n"]);
    $head = trim(sh(['git', 'rev-parse', 'HEAD'], $root));
    $job = runJob($jobs, Release::Steps($root, Release::Plan($root, '0.2.0'), ['c0'], '', 'eta'));
    same('failed', $job['state']);
    same($head, trim(sh(['git', 'rev-parse', 'HEAD'], $root)));
    same('0.1.0', Recipe::VersionOf(Recipe::For($root)));
    ok(!Git::TagExists($root, 'v0.2.0'), 'no tag');
});

test('a push that fails can be undone, or pushed again', function () use ($jobs) {
    global $tmp;
    $root = project('theta');
    $plan = Release::Plan($root, '0.2.0');
    $start = $plan['head'];
    rename("$tmp/origins/theta.git", "$tmp/origins/theta-away.git");     // GitHub is unreachable
    $job = runJob($jobs, Release::Steps($root, $plan, [], 'Notes', 'theta'));
    same('failed', $job['state']);
    ok(str_contains($job['log'], "▶ git push origin main\n") && !str_contains($job['log'], '▶ git push origin v0.2.0'), 'it stopped at the push');
    ok(Git::TagExists($root, 'v0.2.0'), 'the tag was made here');

    same(null, Release::State($root, 'v0.2.0', $start)['tagRemote'], 'origin can\'t be asked');
    try
    {
        Release::Undo($root, 'v0.2.0', $start);
        ok(false, 'undo while GitHub can\'t be asked');
    }
    catch (\InvalidArgumentException) {}

    rename("$tmp/origins/theta-away.git", "$tmp/origins/theta.git");
    $state = Release::State($root, 'v0.2.0', $start);
    ok($state['canUndo'] && $state['canPush'] && $state['committed'], json_encode($state));
    $done = Release::Undo($root, 'v0.2.0', $start);
    same(2, count($done));
    ok(!Git::TagExists($root, 'v0.2.0'), 'the tag is gone');
    same($start, trim(sh(['git', 'rev-parse', '--short', 'HEAD'], $root)));
    same('0.1.0', Recipe::VersionOf(Recipe::For($root)), 'the files are back');
    same('', trim(sh(['git', 'status', '--porcelain'], $root)), 'nothing left over');

    // Again, and this time the push works on the second go.
    rename("$tmp/origins/theta.git", "$tmp/origins/theta-away.git");
    $plan = Release::Plan($root, '0.2.0', false);
    same('failed', runJob($jobs, Release::Steps($root, $plan, [], '', 'theta'))['state']);
    rename("$tmp/origins/theta-away.git", "$tmp/origins/theta.git");
    $job = runJob($jobs, Release::PushSteps($root, 'main', 'v0.2.0', null, '', 'theta'));
    same('ok', $job['state'], $job['log']);
    same(true, Git::RemoteTag($root, 'v0.2.0'));
    same(false, Release::State($root, 'v0.2.0', $start)['canUndo'], 'pushed: no undo');
});

/** Waits for a batch to end (the real runner, bin/batch.php) and returns it. */
function waitBatch(Batch $batches, string $id, int $seconds = 90): array
{
    for ($i = 0; $i < $seconds * 10; $i++)
    {
        $b = $batches->Get($id);
        if ($b['state'] !== 'running')
            return $b;
        usleep(100000);
    }
    throw new \RuntimeException('The batch never finished: ' . json_encode($batches->Get($id)));
}

test('a queued job waits, and can be taken back', function () use ($jobs) {
    $id = $jobs->Queue('waiting', [['label' => 'x', 'argv' => ['true']]], ['kind' => 'release', 'project' => '/nowhere']);
    same('queued', $jobs->Get($id)['state']);
    same('queued', $jobs->Running('release', '/nowhere') === null ? 'queued' : 'running', 'Running() doesn\'t count a queued job');
    ok($jobs->Drop($id), 'dropped');
    same(null, $jobs->Get($id));
});

test('a batch plans every project at once, and refuses one that isn\'t ready', function () use ($jobs) {
    $batches = new Batch($jobs);
    $a = project('batch-a');
    $b = project('batch-b');
    file_put_contents("$b/README.md", "# changed\n");
    $plans = Batch::Plans([['path' => $a], ['path' => $b, 'version' => '1.0.0']]);
    same(['batch-a', 'batch-b'], array_column($plans, 'name'));
    same(['0.1.1', '1.0.0'], array_column($plans, 'version'), 'the suggested version, or the one asked for');
    same([true, false], array_map(fn($p) => $p['plan']['ok'], $plans));
    same('- Add a README', $plans[0]['plan']['notes']);
    try
    {
        $batches->Start([['path' => $a, 'version' => '0.2.0'], ['path' => $b, 'version' => '1.0.0']]);
        ok(false, 'should refuse');
    }
    catch (\InvalidArgumentException $e)
    {
        ok(str_contains($e->getMessage(), 'batch-b: 1 uncommitted change'), 'names the project and why: ' . $e->getMessage());
    }
    same([], array_filter($jobs->List($a, 60), fn($j) => $j['state'] === 'queued'), 'nothing was queued');
    sh(['git', 'checkout', '--', 'README.md'], $b);
});

test('a batch releases one project after another, and a failure doesn\'t stop the next', function () use ($jobs, $tmp) {
    $batches = new Batch($jobs);
    $bad = project('batch-bad', ['tests/ok.php' => "<?php echo \"nope\\n\"; exit(1);\n"]);
    $good = project('batch-good');
    $id = $batches->Start([
        ['path' => $bad, 'version' => '0.2.0'],
        ['path' => $good, 'version' => '0.3.0', 'notes' => '- Shiny', 'tests' => ['c0']],
    ]);
    $b = $batches->Get($id);
    same('Release 2 projects', $b['title']);
    same(['batch-bad', 'batch-good'], array_column($b['items'], 'name'));
    same(['v0.2.0', 'v0.3.0'], array_column($b['items'], 'tag'));
    $b = waitBatch($batches, $id);
    same('failed', $b['state'], json_encode($b));
    same(['failed', 'ok'], array_column($b['items'], 'state'));
    same(['ok' => 1, 'failed' => 1], array_intersect_key($b['exit'], ['ok' => 1, 'failed' => 1]));
    same('', trim(sh(['git', 'tag', '-l', 'v0.2.0'], "$tmp/origins/batch-bad.git")), 'the failed one changed nothing on its origin');
    same('v0.3.0', trim(sh(['git', 'tag', '-l', 'v0.3.0'], "$tmp/origins/batch-good.git")), 'the good one went out');
    same('Release v0.3.0', trim(sh(['git', 'log', '-1', '--format=%s', 'main'], "$tmp/origins/batch-good.git")));
    same("batch-good v0.3.0\n\n- Shiny", trim(sh(['git', 'tag', '-l', '--format=%(contents)', 'v0.3.0'], "$tmp/origins/batch-good.git")), 'its notes');
    // Each release is an ordinary job: the project's page finds it, with the batch it came from.
    $job = $jobs->List($good, 10)[0];
    same(['release', 'ok', $id], [$job['kind'], $job['state'], $job['batch']]);
    $failed = $jobs->List($bad, 10)[0];
    same('failed', $failed['state']);
    ok(str_contains($jobs->Get($failed['id'])['log'], 'nope'), 'its log has what the check printed');
    same($b, $batches->Latest(), 'the newest batch');
});

test('stopping a batch stops the release it\'s on and leaves the rest out', function () use ($jobs, $tmp) {
    $batches = new Batch($jobs);
    $slow = project('batch-slow', ['tests/ok.php' => "<?php sleep(30);\n"]);
    $next = project('batch-next');
    $id = $batches->Start([['path' => $slow, 'version' => '0.2.0'], ['path' => $next, 'version' => '0.2.0']]);
    for ($i = 0; $i < 100 && $batches->Get($id)['items'][0]['state'] !== 'running'; $i++)
        usleep(100000);
    same('running', $batches->Get($id)['items'][0]['state'], 'the first is on its way');
    same('queued', $batches->Get($id)['items'][1]['state'], 'the second waits');
    try
    {
        $batches->Start([['path' => $next, 'version' => '0.2.0']]);
        ok(false, 'a second batch should be refused');
    }
    catch (\InvalidArgumentException $e)
    {
        ok(str_contains($e->getMessage(), 'running already'), $e->getMessage());
    }
    ok($batches->Stop($id), 'stopped');
    $b = $batches->Get($id);
    same('stopped', $b['state']);
    same(['stopped', 'skipped'], array_column($b['items'], 'state'));
    same('stopped', $jobs->List($slow, 10)[0]['state'], 'the release it was on is marked stopped');
    same([], $jobs->List($next, 10), 'the waiting one was taken back');
    same('', trim(sh(['git', 'tag', '-l', 'v0.2.0'], "$tmp/origins/batch-slow.git")), 'nothing went out');
    same(false, $batches->Stop($id), 'stopping again does nothing');
});

test('two batches in the same second: the running one is the latest, and a new one is refused', function () use ($jobs) {
    // Ids are the second plus random bytes, so two started in one second order by chance: the earlier test's batch and
    // the next test's did on a fast machine, and the finished one was taken for the latest.
    $batches = new Batch($jobs);
    $dir = $jobs->Dir();
    $running = '29991231-235959-aaaaaa';
    $done = '29991231-235959-ffffff';
    file_put_contents("$dir/batch-$running.json", json_encode(['id' => $running, 'title' => 'Release 1 projects', 'items' => [], 'started' => time()]));
    file_put_contents("$dir/batch-$running.pid", (string)getmypid());
    file_put_contents("$dir/batch-$done.json", json_encode(['id' => $done, 'title' => 'Release 1 projects', 'items' => [], 'started' => time()]));
    file_put_contents("$dir/batch-$done.exit", json_encode(['state' => 'ok', 'ok' => 1, 'failed' => 0, 'at' => time()]));
    try
    {
        same($running, $batches->Latest()['id'], 'the running batch is the latest, whatever the names say');
        same($running, $batches->Running()['id']);
        try
        {
            $batches->Start([['path' => project('batch-tie'), 'version' => '0.2.0']]);
            ok(false, 'a second batch should be refused');
        }
        catch (\InvalidArgumentException $e)
        {
            ok(str_contains($e->getMessage(), 'running already'), $e->getMessage());
        }
        unlink("$dir/batch-$running.pid");
        file_put_contents("$dir/batch-$running.exit", json_encode(['state' => 'failed', 'ok' => 0, 'failed' => 1, 'at' => time()]));
        same($done, $batches->Latest()['id'], 'nothing running: the newest name');
        same(null, $batches->Running());
    }
    finally
    {
        foreach ([$running, $done] as $id)
            foreach (['json', 'pid', 'exit', 'log'] as $ext)
                @unlink("$dir/batch-$id.$ext");
    }
});

test('Release notes are marked for xe-market (it shows them as the version\'s changes)', function () {
    same("<!-- changes -->\n- Fixed saving\n<!-- /changes -->", Release::Marked("  - Fixed saving\n"));
    same('', Release::Marked(" \n"), 'no notes, no marks');
});

test('undo only takes back the release\'s own commit', function () use ($jobs) {
    $root = project('lambda');
    $start = Release::Plan($root, '0.2.0')['head'];
    same('ok', runJob($jobs, Release::Steps($root, Release::Plan($root, '0.2.0'), [], '', 'lambda'))['state']);
    $plan = Release::Plan($root, '0.3.0');
    sh(['git', 'remote', 'set-url', 'origin', '/nowhere'], $root);
    same('failed', runJob($jobs, Release::Steps($root, $plan, [], '', 'lambda'))['state']);
    sh(['git', 'remote', 'set-url', 'origin', 'https://github.com/example/lambda.git'], $root);
    // Asked with the wrong starting point (before the pushed 0.2.0 release): the commit isn't touched.
    $state = Release::State($root, 'v0.3.0', $start);
    same(false, $state['committed'], 'not straight on top of that start');
    Release::Undo($root, 'v0.3.0', $start);
    same('Release v0.3.0', trim(sh(['git', 'log', '-1', '--format=%s'], $root)), 'the commit stays');
    ok(!Git::TagExists($root, 'v0.3.0'), 'the unpushed tag went');
    // With the right one it goes.
    same(['undid the "Release v0.3.0" commit (the version files are back too)'], Release::Undo($root, 'v0.3.0', $plan['head']));
    same('Release v0.2.0', trim(sh(['git', 'log', '-1', '--format=%s'], $root)));
});

test('the project list reads xe-developer\'s, and hides without changing it', function () {
    global $tmp;
    $a = project('iota');
    $b = project('kappa');
    $db = "$tmp/xedev/xe-developer.sqlite";
    @mkdir(dirname($db), 0700, true);
    $pdo = new \PDO("sqlite:$db");
    $pdo->exec('CREATE TABLE projects (path TEXT PRIMARY KEY, added_at TEXT, opened_at TEXT)');
    $pdo->prepare('INSERT INTO projects (path) VALUES (?), (?)')->execute([$a, '/nowhere/gone']);
    $projects = new Projects(new Settings("$tmp/settings-list.json"), $db);
    same(['gone', 'iota'], array_column($projects->List(), 'name'));
    same(false, $projects->List()[0]['exists']);
    same('kappa', $projects->Add($b)['name']);
    same('kappa', $projects->Add('\\\\?\\' . $b)['name'], 'a verbatim path (an older launcher\'s open URL) finds the folder');
    same('C:\\dev\\app', Projects::Plain('\\\\?\\C:\\dev\\app'));
    same('\\\\server\\share\\app', Projects::Plain('\\\\?\\UNC\\server\\share\\app'));
    same('/home/me/app', Projects::Plain('/home/me/app'));
    ok($projects->Known($b) && $projects->Known($a) && !$projects->Known('/etc'), 'known');
    $projects->Remove($a);
    ok(!$projects->Known($a), 'hidden here');
    same(2, (int)$pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn(), 'xe-developer\'s list is untouched');
    $projects->Add($a);
    ok($projects->Known($a), 'shown again');
    try
    {
        $projects->Add("$tmp/work/iota/launcher");
        ok(false, 'a folder inside a repository');
    }
    catch (\InvalidArgumentException) {}
});

test('GitHub repositories from remotes, releases and runs', function () {
    same('acidtumbleweed/xe-deploy', GitHub::RepoOf('https://github.com/acidtumbleweed/xe-deploy.git'));
    same('acidtumbleweed/xe-deploy', GitHub::RepoOf('git@github.com:acidtumbleweed/xe-deploy.git'));
    same('o/r', GitHub::RepoOf('https://x-access-token:abc@github.com/o/r'));
    same(null, GitHub::RepoOf('https://gitlab.com/o/r.git'));
    same(3, GitHub::Releases('o/r')[0]['assets'][0]['downloads']);
    same('success', GitHub::Runs('o/r', 'v0.1.0')[0]['conclusion']);
});

test('release notes leave out release commits and merges', function () {
    same("- One\n- Two", Release::DraftNotes([
        ['subject' => 'Two'], ['subject' => 'Merge branch x'], ['subject' => 'Release v0.1.0'], ['subject' => 'One'],
    ]));
});

test('keys: a main key, encrypted copies on drives, a backup that never touches this computer, GitHub', function () use ($tmp) {
    Keys::$keyFile = "$tmp/keys/config/phpxe-desktop/signing.key";
    $drive = "$tmp/keys/media/me/STICK ONE";
    $drive2 = "$tmp/keys/media/me/stick2";
    @mkdir($drive, 0700, true);
    @mkdir($drive2, 0700, true);
    Keys::$root = "$tmp/keys";
    Keys::$mounts = "/dev/sda1 /proc/x vfat rw 0 0\n/dev/sdb1 " . str_replace(' ', '\\040', $drive) . " vfat rw 0 0\n";
    $pass = 'correct horse battery';

    same(false, Keys::Main()['exists']);
    $m = Keys::MakeMain();
    ok(Keys::ValidPublic($m['public']), 'a public key');
    same(sprintf('%o', 0600), sprintf('%o', fileperms(Keys::$keyFile) & 0777), 'the key file is private');
    same($m['public'] . "\n", file_get_contents(dirname(Keys::$keyFile) . '/signing.pub'));
    try { Keys::MakeMain(); ok(false, 'a second key'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'already'), 'never over a key'); }

    // Drives: from the mount table (an escaped space in the name).
    $drives = Keys::Drives();
    same([$drive], array_column($drives, 'path'), 'mount points under media only');

    try { Keys::SaveMain($drive, 'short'); ok(false, 'a short passphrase'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'at least'), 'too short'); }
    $place = Keys::SaveMain($drive, $pass);
    same($m['public'], $place['main']);
    $enc = file_get_contents("$drive/phpxe-keys/signing.key.enc");
    ok(!str_contains($enc, trim(file_get_contents(Keys::$keyFile))), 'the copy is encrypted');
    same(trim(file_get_contents(Keys::$keyFile)), Keys::Decrypt($enc, $pass));
    try { Keys::Decrypt($enc, 'the wrong passphrase'); ok(false, 'a wrong passphrase'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'doesn\'t open'), 'wrong passphrase'); }
    ok(is_file("$drive/phpxe-keys/README.txt") && is_file("$drive/phpxe-keys/decrypt-key.php"), 'a README and the decrypt script');

    // decrypt-key.php opens it without xe-deploy.
    $p = proc_open([PHP_BINARY, "$drive/phpxe-keys/decrypt-key.php", "$drive/phpxe-keys/signing.key.enc"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', Places::Null(), 'w']], $pipes);
    fwrite($pipes[0], "$pass\n");
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    same(0, proc_close($p), 'decrypt-key.php: ' . $out);
    same(trim(file_get_contents(Keys::$keyFile)), trim($out));

    // The backup: made on the drive only.
    $b = Keys::MakeBackup($drive, $pass);
    same($b['public'], $b['place']['backup']);
    same([], glob(dirname(Keys::$keyFile) . '/backup*'), 'nothing of the backup on this computer');
    try { Keys::MakeBackup($drive, $pass); ok(false, 'a second backup'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'already'), 'one backup per drive'); }
    $p2 = Keys::Copy($drive, $drive2);
    same([$m['public'], $b['public']], [$p2['main'], $p2['backup']], 'copied as they are');
    same($enc, file_get_contents("$drive2/phpxe-keys/signing.key.enc"));

    // A backup made before xe-deploy (phpxe-desktop key new <drive>/backup.key): encrypted, then the plain file goes.
    $drive3 = "$tmp/keys/old-stick";
    @mkdir($drive3);
    $oldSeed = bin2hex(random_bytes(32));
    file_put_contents("$drive3/backup.key", "$oldSeed\n");
    file_put_contents("$drive3/backup.pub", Keys::PublicOf($oldSeed) . "\n");
    same(['backup.key' => Keys::PublicOf($oldSeed)], Keys::Place($drive3)['plain']);
    $e = Keys::EncryptPlain($drive3, 'backup.key', $pass);
    same(Keys::PublicOf($oldSeed), $e['place']['backup']);
    same([], $e['place']['plain']);
    ok(!file_exists("$drive3/backup.key") && !file_exists("$drive3/backup.pub"), 'the plain files are gone');
    same($oldSeed, Keys::Decrypt(file_get_contents("$drive3/phpxe-keys/backup.key.enc"), $pass));
    try { Keys::EncryptPlain($drive3, '../x.key', $pass); ok(false, 'a path'); } catch (\RuntimeException) {}

    // A lost computer: the key comes back from the second drive.
    rename(Keys::$keyFile, Keys::$keyFile . '.gone');
    same($m['public'], Keys::Restore($drive2, $pass)['public']);
    try { Keys::Restore($drive2, $pass); ok(false, 'restore over a key'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'Couldn\'t create'), 'never over a key'); }

    // A leaked key: the backup vouches for a new one.
    try { Keys::Replace($drive, 'the wrong passphrase'); ok(false, 'replace with a wrong passphrase'); } catch (\RuntimeException $e) { same($m['public'], Keys::Main()['public'], 'nothing changed'); }
    $new = Keys::Replace($drive, $pass);
    ok($new['public'] !== $m['public'], 'a new key');
    ok(is_file($new['old']), 'the old key is moved aside');
    same(1, count($new['endorsements']));
    same($b['public'], Keys::CheckEndorsement($new['endorsements'][0], $new['public']), 'the backup vouches for it');
    same(null, Keys::CheckEndorsement($new['endorsements'][0], $m['public']), 'only for that key');
    try { Keys::SaveMain($drive, $pass); ok(false, 'over another main key'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'another main key'), 'a drive keeps the key it has'); }

    // GitHub: the key goes to gh on stdin, the endorsement as a variable.
    $calls = [];
    Keys::$gh = function (array $argv, ?string $in) use (&$calls) { $calls[] = [$argv, $in]; return ['code' => 0, 'out' => '']; };
    same(['secret' => true, 'variable' => true], Keys::ToGitHub('o/app'));
    same(['gh', 'secret', 'set', 'PHPXE_SIGNING_KEY', '--repo', 'o/app'], $calls[0][0]);
    same(trim(file_get_contents(Keys::$keyFile)), $calls[0][1], 'on stdin');
    ok(!in_array(trim(file_get_contents(Keys::$keyFile)), array_merge(...array_column($calls, 0)), true), 'never in an argument');
    same($new['endorsements'][0], end($calls[1][0]));
    try { Keys::ToGitHub('not a repo'); ok(false, 'a bad repo'); } catch (\RuntimeException) {}
    Keys::$gh = null;

    // phpxe-desktop itself accepts what xe-deploy made (when it's here).
    $tool = getenv('PHPXE_DESKTOP') ?: (XeDeploy\Proc::Which('phpxe-desktop') ?? '');
    if ($tool !== '' && Places::Runs($tool))
    {
        file_put_contents("$tmp/keys/file", 'an app');
        exec(escapeshellarg($tool) . ' sign ' . escapeshellarg("$tmp/keys/file") . ' --key ' . escapeshellarg(Keys::$keyFile) . ' 2>&1', $o1, $c1);
        same(0, $c1, 'phpxe-desktop sign: ' . implode("\n", $o1));
        ok(str_contains(file_get_contents("$tmp/keys/file.sig"), 'endorsed-by ' . $b['public']), 'the .sig carries the endorsement');
        exec(escapeshellarg($tool) . ' verify ' . escapeshellarg("$tmp/keys/file") . ' --public ' . $b['public'] . ' 2>&1', $o2, $c2);
        same(0, $c2, 'phpxe-desktop verify for the backup: ' . implode("\n", $o2));
    }
    Keys::$keyFile = null;
    Keys::$mounts = null;
    Keys::$root = '';
});

/** xe-agent's drive vault, in memory: two drives; the person's answer in xe-agent's window is `$answer`. */
final class FakeVault
{
    public array $items = []; // drive => name => [data, label, locked]
    public string $answer = 'yes';
    public array $saves = [];

    public function Status(): string { return 'allowed'; }
    public function VaultDrives(): array { return [['path' => '/m/red', 'name' => 'red', 'writable' => true, 'vault' => true], ['path' => '/m/blue', 'name' => 'blue', 'writable' => true, 'vault' => true]]; }
    public function VaultList(?string $drive = null): array
    {
        $out = [];
        foreach ($this->items as $d => $items)
            foreach ($items as $n => $i)
                $out[] = ['drive' => $d, 'drive_name' => basename($d), 'name' => $n, 'label' => $i[1], 'saved' => '2026-12-07T10:00:00Z', 'bytes' => strlen($i[0]), 'locked' => $i[2]];
        return $out;
    }
    public function VaultSave(string $name, string $data, array $opts = []): array
    {
        $this->Answer();
        $d = $opts['drive'] ?? '/m/red';
        $this->items[$d][$name] = [$data, $opts['label'] ?? '', !empty($opts['protect'])];
        $this->saves[] = $opts;
        return ['drive' => $d, 'name' => $name, 'label' => $opts['label'] ?? '', 'saved' => '2026-12-07T10:00:00Z', 'bytes' => strlen($data), 'locked' => !empty($opts['protect'])];
    }
    public function VaultLoad(string $name, ?string $drive = null): array
    {
        $this->Answer();
        foreach ($this->items as $d => $items)
            if (($drive === null || $d === $drive) && isset($items[$name]))
                return ['data' => $items[$name][0], 'name' => $name, 'drive' => $d];
        throw new \XeAgent\Client\XeAgentError('not_found', 'none');
    }
    private function Answer(): void
    {
        if ($this->answer !== 'yes')
            throw new \XeAgent\Client\XeAgentError($this->answer, 'no');
    }
}

test('keys in the drive vault: saved, made there, put back, copied, and the backup vouches from it', function () use ($tmp) {
    require_once __DIR__ . '/../lib/XeAgent.php';
    Keys::$keyFile = "$tmp/vault-keys/config/signing.key";
    $vault = new FakeVault();
    Keys::$vault = fn() => $vault;
    Keys::ForgetAgent();
    $m = Keys::MakeMain();
    same([], Keys::VaultState()['items']);
    Keys::VaultSaveMain();
    $state = Keys::VaultState();
    same([['kind' => 'main', 'public' => $m['public'], 'drive' => '/m/red', 'drive_name' => 'red', 'saved' => '2026-12-07T10:00:00Z', 'locked' => false]], $state['items'], 'the label names the public key');
    $b = Keys::VaultMakeBackup();
    same(true, $vault->saves[1]['protect'], 'the backup gets a password of its own');
    same([], glob(dirname(Keys::$keyFile) . '/backup*'), 'nothing of the backup on this computer');
    try { Keys::VaultMakeBackup('/m/blue'); ok(false, 'a second backup'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'already'), $e->getMessage()); }
    Keys::VaultCopy('backup', '/m/red', '/m/blue');
    same(true, $vault->items['/m/blue']['backup-key'][2], 'a copied backup keeps its own password');
    same($vault->items['/m/red']['backup-key'][0], $vault->items['/m/blue']['backup-key'][0]);

    // A lost computer: back from the vault; never over a key.
    rename(Keys::$keyFile, Keys::$keyFile . '.gone');
    same($m['public'], Keys::VaultRestore()['public']);
    try { Keys::VaultRestore(); ok(false, 'over a key'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'Couldn\'t create'), 'never over a key'); }

    // A leaked key: the vault's backup vouches for a new one.
    $vault->answer = 'rejected';
    try { Keys::VaultReplace(); ok(false, 'said no'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'said no'), $e->getMessage()); same($m['public'], Keys::Main()['public'], 'nothing changed'); }
    $vault->answer = 'yes';
    $new = Keys::VaultReplace('/m/blue');
    ok($new['public'] !== $m['public'], 'a new key');
    same($b['public'], Keys::CheckEndorsement($new['endorsements'][0], $new['public']), 'the backup vouches for it');
    try { Keys::VaultSaveMain('/m/red'); ok(false, 'over another main key'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'another main key'), $e->getMessage()); }
    Keys::VaultSaveMain('/m/blue');
    rename(Keys::$keyFile, Keys::$keyFile . '.gone2');
    @unlink(Keys::$keyFile . '.endorsements');
    same($new['endorsements'], Keys::VaultRestore('/m/blue')['endorsements'], 'the endorsement travels with the key');

    // A phpxe-keys/ copy moves into the vault (the copy stays).
    $drive = "$tmp/vault-keys/stick";
    @mkdir($drive, 0700, true);
    Keys::SaveMain($drive, 'a long passphrase here');
    $vault->items = [];
    Keys::IntoVault($drive, 'main', 'a long passphrase here');
    same($new['public'], Keys::VaultState()['items'][0]['public']);
    ok(is_file("$drive/phpxe-keys/signing.key.enc"), 'the old copy stays');
    try { Keys::IntoVault($drive, 'main', 'the wrong passphrase'); ok(false, 'wrong passphrase'); } catch (\RuntimeException) { }

    // Without xe-agent.
    Keys::$vault = fn() => null;
    Keys::ForgetAgent();
    same(false, Keys::VaultState()['running']);
    try { Keys::VaultSaveMain(); ok(false, 'without xe-agent'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'xe-agent'), $e->getMessage()); }
    Keys::$vault = null;
    Keys::ForgetAgent();
    Keys::$keyFile = null;
});

test('the manifest offers xe-widget the same widgets the hello declares', function () {
    $m = json_decode(file_get_contents(__DIR__ . '/../phpxe-desktop.json'), true);
    same(Widget::DECLARED, $m['offers']['com.acidtumbleweed.xewidget']['widgets'] ?? null, 'phpxe-desktop.json offers');
});

test('the To push widget: what waits, escaped, sent only when it changed, never breaks', function () use ($tmp) {
    $rows = [
        ['name' => 'clean', 'path' => '/a', 'ahead' => 0, 'changed' => 0, 'branch' => 'main', 'upstream' => true, 'lastCommit' => ['x']],
        ['name' => '<b>evil</b>', 'path' => '/b', 'ahead' => 2, 'changed' => 1, 'branch' => 'main', 'upstream' => true, 'lastCommit' => ['x']],
        ['name' => 'new', 'path' => '/c', 'ahead' => 0, 'changed' => 0, 'branch' => 'dev', 'upstream' => false, 'lastCommit' => ['x']],
        ['name' => 'nogit', 'path' => '/d'],
    ];
    $w = Widget::Waiting($rows);
    same(['<b>evil</b>', 'new'], array_column($w, 'name'));
    same('2 commits + 1 changed file', $w[0]['why']);
    $c = Widget::Content($w);
    ok(str_contains($c['html'], '&lt;b&gt;evil&lt;/b&gt;') && !str_contains($c['html'], '<b>evil'), 'escaped');
    ok(str_contains($c['html'], '2 projects to push'), 'header');
    ok(str_contains(Widget::Content([])['html'], 'Everything is pushed'), 'all pushed');

    $board = new class { public array $sent = []; public function Send(string $n, array $c): void { $this->sent[] = $n; } };
    $stamp = "$tmp/widget.sha1";
    same(false, Widget::Update($rows, $stamp, fn() => null), 'xe-widget not running');
    same(true, Widget::Update($rows, $stamp, fn() => $board));
    same(false, Widget::Update($rows, $stamp, fn() => $board), 'unchanged: not sent again');
    same(['unpushed'], $board->sent);
    same(false, Widget::Update(array_slice($rows, 0, 1), $stamp, fn() => throw new \RuntimeException('down')), 'an error never escapes');
    same(true, Widget::Update(array_slice($rows, 0, 1), $stamp, fn() => $board));
});

rm_rf($tmp);
echo "\n" . ($failed ? "$failed failed, " : '') . "$passed passed" . ($skipped ? ", $skipped left out on Windows" : '') . "\n";
exit($failed ? 1 : 0);
