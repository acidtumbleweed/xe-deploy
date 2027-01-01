<?php

/*
 * xe-deploy's front controller: every request that isn't a file in public/ comes here.
 *
 *   GET  /                          the page (drawn by js/deploy.js)
 *   GET  /open?path=                from `xe-deploy <folder>` (xe-developer's Release button): the page, opening it
 *   GET  /api/projects              every project with where it stands (this computer only: quick)
 *   GET  /api/project?path=         one project, with its recent commits
 *   GET  /api/github?path=[&fresh=1][&tag=]   its GitHub releases and Actions runs
 *   GET  /api/jobs?path=, /api/jobs/{id}?from=, /api/release/state?id=
 *   GET  /api/batch[?id=]           a batch of releases (the newest without an id): each project's state
 *   GET  /api/keys                  the signing keys: main, backup, drives, which repositories need the secret
 *   POST /api/projects/add|remove, /api/fetch, /api/plan, /api/release, /api/release/undo|push|notes, /api/jobs/stop
 *   POST /api/batch/plan            every ticked project's plan at once (one parallel fetch)
 *   POST /api/batch/release|stop    release them one after another (src/Batch.php) / stop the batch
 *   POST /api/keys/main|place|save|backup|encrypt|copy|restore|replace|github|secret   (see src/Keys.php)
 *
 * POSTs need header X-Xe-Deploy: 1 and a local Host. Paths must be on the project list. It runs the same in
 * phpxe-desktop and in a browser (PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8180 -t public).
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use XeDeploy\Batch;
use XeDeploy\Git;
use XeDeploy\GitHub;
use XeDeploy\Jobs;
use XeDeploy\Keys;
use XeDeploy\Projects;
use XeDeploy\Recipe;
use XeDeploy\Release;
use XeDeploy\Settings;
use XeDeploy\Widget;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XEDEPLOY_DATA') ?: __DIR__ . '/../storage/data');
$cacheDir = $desktop ? Desktop::CacheDir() : (getenv('XEDEPLOY_CACHE') ?: __DIR__ . '/../storage/cache');
@mkdir($dataDir, 0775, true);
@mkdir($cacheDir, 0775, true);

$settings = new Settings("$dataDir/settings.json");
// The drive vault every xe app shares, through xe-agent (its client, copied from xe-agent, in lib/).
require_once __DIR__ . '/../lib/XeAgent.php';
require_once __DIR__ . '/../lib/XeWidget.php';
Keys::$vault = fn() => \XeAgent\Client\XeAgent::Connect('com.acidtumbleweed.xedeploy', 'xe-deploy', [], "$dataDir/xe-agent.key",
    'Keeps your signing keys in the drive vault.');
$xeDevDb = getenv('XEDEPLOY_XEDEV_DB') ?: ($desktop ? Projects::XeDeveloperDb($dataDir) : null);
$projects = new Projects($settings, $xeDevDb ?: null);
$jobs = new Jobs("$dataDir/jobs");
$batches = new Batch($jobs);
GitHub::SetCache("$cacheDir/github");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function body(): array
{
    $data = json_decode((string)file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function str_in(array $b, string $k): string
{
    return is_string($b[$k] ?? null) ? trim($b[$k]) : '';
}

/** A project path from the request that's on the list (else 404). */
function project_path(Projects $projects, string $p): string
{
    $p = rtrim($p, '/\\');
    if ($p === '' || !$projects->Known($p))
        json_out(['error' => 'That project isn\'t on the list.'], 404);
    if (!is_dir("$p/.git"))
        json_out(['error' => "$p isn't a git repository (any more)."], 422);
    return $p;
}

/** The items of a batch request: each a project on the list (else 404), with what the page sent along. */
function batch_items(Projects $projects, array $b): array
{
    $items = [];
    foreach (is_array($b['items'] ?? null) ? $b['items'] : [] as $it)
    {
        if (!is_array($it))
            continue;
        $item = ['path' => project_path($projects, str_in($it, 'path')), 'version' => str_in($it, 'version')];
        if (is_string($it['notes'] ?? null))
            $item['notes'] = $it['notes'];
        if (is_array($it['tests'] ?? null))
            $item['tests'] = array_values(array_filter($it['tests'], 'is_string'));
        $items[] = $item;
    }
    return $items;
}

/** A release job by id (with its meta), else 404. */
function release_job(Jobs $jobs, Projects $projects, string $id): array
{
    $job = $jobs->Get($id, PHP_INT_MAX);
    if ($job === null || ($job['kind'] ?? '') !== 'release' || !$projects->Known((string)($job['project'] ?? '')))
        json_out(['error' => 'No such release.'], 404);
    return $job;
}

if ($method === 'POST')
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (($_SERVER['HTTP_X_XE_DEPLOY'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        json_out(['error' => 'Not from xe-deploy.'], 403);
    $b = body();
    ignore_user_abort(true);
    set_time_limit(120);
    try
    {
        switch ($path)
        {
            case '/api/projects/add':
                json_out(['ok' => true, 'project' => $projects->Add(str_in($b, 'path'))]);
            case '/api/projects/remove':
                $projects->Remove(project_path($projects, str_in($b, 'path')));
                json_out(['ok' => true]);
            case '/api/fetch':
                $root = project_path($projects, str_in($b, 'path'));
                $r = Git::Run($root, ['fetch', '--tags', '--prune', 'origin'], 60);
                if ($r['code'] !== 0)
                    json_out(['error' => 'git fetch: ' . trim($r['out'])], 422);
                json_out(['ok' => true]);
            case '/api/plan':
                json_out(Release::Plan(project_path($projects, str_in($b, 'path')), str_in($b, 'version'), !isset($b['fetch']) || !empty($b['fetch'])));
            case '/api/release':
                $root = project_path($projects, str_in($b, 'path'));
                foreach ($jobs->List($root, Jobs::KEEP) as $j)
                    if (($j['kind'] ?? '') === 'release' && in_array($j['state'], ['running', 'queued'], true))
                        json_out(['error' => $j['state'] === 'running' ? 'A release of this project is running already.' : 'A release of this project is waiting in a batch already.', 'job' => $j['id']], 409);
                $plan = Release::Plan($root, str_in($b, 'version'));
                if (!$plan['ok'])
                    json_out(['error' => 'Something stands in the way: look at the checks.', 'plan' => $plan], 422);
                $notes = is_string($b['notes'] ?? null) ? $b['notes'] : '';
                $tests = array_values(array_filter((array)($b['tests'] ?? []), 'is_string'));
                $name = Projects::NameOf($root);
                $id = $jobs->Start("Release $name {$plan['tag']}", Release::Steps($root, $plan, $tests, $notes, $name), [
                    'kind' => 'release', 'project' => $root, 'tag' => $plan['tag'], 'version' => $plan['version'], 'branch' => $plan['branch'],
                    'startHead' => $plan['head'], 'repo' => $plan['repo'], 'workflow' => $plan['workflow'] !== null,
                    'notes' => trim(mb_substr($notes, 0, Release::MAX_NOTES)), 'name' => $name,
                ]);
                if ($plan['repo'])
                    GitHub::Forget($plan['repo']);
                json_out(['ok' => true, 'job' => $id]);
            case '/api/release/undo':
                $job = release_job($jobs, $projects, str_in($b, 'id'));
                if ($job['state'] === 'running')
                    json_out(['error' => 'It\'s still running: stop it first.'], 409);
                json_out(['ok' => true, 'done' => Release::Undo($job['project'], $job['tag'], $job['startHead'] ?? null)]);
            case '/api/release/push':
                $job = release_job($jobs, $projects, str_in($b, 'id'));
                $state = Release::State($job['project'], $job['tag'], $job['startHead'] ?? null);
                if (!$state['canPush'])
                    json_out(['error' => 'There\'s nothing to push: ' . ($state['tagRemote'] ? 'the tag is on GitHub already.' : 'the tag isn\'t here.')], 422);
                $steps = Release::PushSteps($job['project'], (string)$job['branch'], $job['tag'], $job['workflow'] ? null : ($job['repo'] ?? null), (string)($job['notes'] ?? ''), (string)$job['name']);
                $id = $jobs->Start("Push {$job['name']} {$job['tag']}", $steps, array_diff_key($job, array_flip(['id', 'title', 'steps', 'state', 'exit', 'log', 'next', 'started'])));
                json_out(['ok' => true, 'job' => $id]);
            case '/api/release/notes':
                $job = release_job($jobs, $projects, str_in($b, 'id'));
                $added = !empty($job['repo']) && Release::AddNotes($job['repo'], $job['tag'], (string)($job['notes'] ?? ''));
                if ($added)
                    $settings->SetIn('notesAdded', "{$job['repo']}@{$job['tag']}", true);
                json_out(['ok' => true, 'added' => $added]);
            case '/api/keys/main':
                json_out(['ok' => true, 'main' => Keys::MakeMain()]);
            case '/api/keys/place':
                $p = str_in($b, 'path');
                if ($p === '' || $p[0] !== '/' || !is_dir($p))
                    json_out(['error' => 'Pick a folder that exists.'], 422);
                json_out(['ok' => true, 'place' => Keys::Place($p)]);
            case '/api/keys/save':
                json_out(['ok' => true, 'place' => Keys::SaveMain(str_in($b, 'path'), (string)($b['passphrase'] ?? ''))]);
            case '/api/keys/backup':
                $r = Keys::MakeBackup(str_in($b, 'path'), (string)($b['passphrase'] ?? ''));
                $settings->Set('backupKey', $r['public']);
                json_out(['ok' => true] + $r);
            case '/api/keys/encrypt':
                $r = Keys::EncryptPlain(str_in($b, 'path'), str_in($b, 'file'), (string)($b['passphrase'] ?? ''));
                $settings->Set('backupKey', $r['public']);
                json_out(['ok' => true] + $r);
            case '/api/keys/copy':
                json_out(['ok' => true, 'place' => Keys::Copy(str_in($b, 'from'), str_in($b, 'to'))]);
            case '/api/keys/restore':
                json_out(['ok' => true, 'main' => Keys::Restore(str_in($b, 'path'), (string)($b['passphrase'] ?? ''))]);
            case '/api/keys/replace':
                json_out(['ok' => true, 'main' => Keys::Replace(str_in($b, 'path'), (string)($b['passphrase'] ?? ''))]);
            case '/api/keys/vault/save':
                set_time_limit(0);
                json_out(['ok' => true, 'saved' => Keys::VaultSaveMain(str_in($b, 'drive') ?: null)]);
            case '/api/keys/vault/backup':
                set_time_limit(0);
                $r = Keys::VaultMakeBackup(str_in($b, 'drive') ?: null, ($b['protect'] ?? true) !== false);
                $settings->Set('backupKey', $r['public']);
                json_out(['ok' => true] + $r);
            case '/api/keys/vault/restore':
                set_time_limit(0);
                json_out(['ok' => true, 'main' => Keys::VaultRestore(str_in($b, 'drive') ?: null)]);
            case '/api/keys/vault/replace':
                set_time_limit(0);
                json_out(['ok' => true, 'main' => Keys::VaultReplace(str_in($b, 'drive') ?: null)]);
            case '/api/keys/vault/copy':
                set_time_limit(0);
                json_out(['ok' => true, 'saved' => Keys::VaultCopy(str_in($b, 'kind'), str_in($b, 'from'), str_in($b, 'to'))]);
            case '/api/keys/vault/into':
                set_time_limit(0);
                $r = Keys::IntoVault(str_in($b, 'path'), str_in($b, 'kind'), (string)($b['passphrase'] ?? ''), str_in($b, 'drive') ?: null);
                if (str_in($b, 'kind') === 'backup')
                    $settings->Set('backupKey', $r['public']);
                json_out(['ok' => true, 'saved' => $r]);
            case '/api/keys/github':
                $repo = str_in($b, 'repo');
                $repos = array_column(key_projects($projects), 'repo');
                if (!in_array($repo, $repos, true))
                    json_out(['error' => 'That repository isn\'t one of your projects\'.'], 422);
                json_out(['ok' => true] + Keys::ToGitHub($repo));
            case '/api/keys/secret':
                // Only when asked, to copy it: for adding the secret on GitHub by hand.
                $main = Keys::Main();
                if ($main['public'] === null)
                    json_out(['error' => 'There\'s no main key.'], 422);
                json_out(['key' => trim((string)file_get_contents($main['file'])), 'endorsements' => implode("\n", $main['endorsements'])]);
            case '/api/jobs/stop':
                $job = release_job($jobs, $projects, str_in($b, 'id'));
                json_out(['ok' => $jobs->Stop($job['id'])]);
            case '/api/batch/plan':
                $items = batch_items($projects, $b);
                if ($items === [])
                    json_out(['error' => 'No projects to plan.'], 422);
                json_out(['items' => Batch::Plans($items)]);
            case '/api/batch/release':
                $id = $batches->Start(batch_items($projects, $b));
                json_out(['ok' => true, 'batch' => $id]);
            case '/api/batch/stop':
                json_out(['ok' => $batches->Stop(str_in($b, 'id'))]);
            default:
                json_out(['error' => 'Not found'], 404);
        }
    }
    catch (\InvalidArgumentException | \RuntimeException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
}

/** The projects released by a GitHub workflow that reads PHPXE_SIGNING_KEY: name, path, repo, secret (set? null = can't tell). */
function key_projects(Projects $projects, bool $ask = false): array
{
    $out = [];
    foreach ($projects->List() as $p)
    {
        if (!$p['exists'] || !$p['git'])
            continue;
        $wf = Recipe::Workflow($p['path']);
        $repo = Git::Status($p['path'])['github'] ?? null;
        if ($wf === null || $repo === null || !in_array(Keys::SECRET, array_column($wf['secrets'], 'name'), true))
            continue;
        $secrets = $ask ? GitHub::Secrets($repo) : null;
        $vars = $ask ? GitHub::Variables($repo) : null;
        $out[] = ['name' => $p['name'], 'path' => $p['path'], 'repo' => $repo,
            'secret' => $secrets === null ? null : in_array(Keys::SECRET, $secrets, true),
            'variable' => $vars === null ? null : ($vars[Keys::VARIABLE] ?? null),
            'readsVariable' => in_array(Keys::VARIABLE, $wf['vars'] ?? [], true)];
    }
    return $out;
}

if ($path === '/api/keys')
{
    $main = Keys::Main();
    $backup = $settings->Get('backupKey');
    json_out([
        'main' => $main,
        'backup' => is_string($backup) && Keys::ValidPublic($backup) ? $backup : null,
        'drives' => Keys::Drives(),
        'vault' => Keys::VaultState(),
        'projects' => key_projects($projects, true),
        'gh' => GitHub::SignedIn() ? GitHub::User() : null,
        'minPassphrase' => Keys::MIN_PASSPHRASE,
    ]);
}

if ($path === '/api/projects')
{
    $out = [];
    foreach ($projects->List() as $p)
    {
        if ($p['exists'] && $p['git'])
        {
            $o = Release::Overview($p['path']);
            $p += [
                'version' => $o['version'], 'lastTag' => $o['git']['lastTag']['name'] ?? null, 'unreleased' => $o['unreleased'],
                'changed' => $o['git']['changedCount'], 'ahead' => $o['git']['ahead'], 'behind' => $o['git']['behind'],
                'branch' => $o['git']['branch'], 'github' => $o['git']['github'], 'pendingVersion' => $o['pendingVersion'],
                'lastCommit' => $o['git']['lastCommit'], 'upstream' => $o['git']['upstream'] !== null,
            ];
        }
        $out[] = $p;
    }
    // Our "To push" widget on xe-widget's board, when it runs (sent only when it changed; never breaks the page).
    if ($desktop)
        Widget::Update($out, "$cacheDir/widget.sha1", fn() => \XeWidget\Client\XeWidget::Connect('com.acidtumbleweed.xedeploy', 'xe-deploy',
            Widget::DECLARED, "$dataDir/xe-widget.key", 'Shows which projects have work to push.'));
    json_out(['projects' => $out, 'xeDeveloper' => $xeDevDb !== null && is_file((string)$xeDevDb), 'gh' => GitHub::SignedIn() ? GitHub::User() : null]);
}

if ($path === '/api/project')
{
    $root = project_path($projects, (string)($_GET['path'] ?? ''));
    $o = Release::Overview($root);
    $o['recent'] = Git::Commits($root, 'HEAD', 30);
    $o['notes'] = Release::DraftNotes($o['git']['since']);
    $o['jobs'] = array_values(array_filter($jobs->List($root, 10), fn($j) => ($j['kind'] ?? '') === 'release'));
    json_out($o);
}

if ($path === '/api/github')
{
    $root = project_path($projects, (string)($_GET['path'] ?? ''));
    $repo = Git::Status($root)['github'] ?? null;
    if ($repo === null)
        json_out(['repo' => null]);
    $fresh = !empty($_GET['fresh']);
    $tag = is_string($_GET['tag'] ?? null) && preg_match('~^[A-Za-z0-9._/-]{1,60}$~', $_GET['tag']) ? $_GET['tag'] : null;
    $releases = GitHub::Releases($repo, 10, $fresh);
    foreach ($releases ?? [] as &$r)
        $r['notesAdded'] = (bool)$settings->GetIn('notesAdded', "$repo@{$r['tag']}", false);
    unset($r);
    json_out([
        'repo' => $repo,
        'signedIn' => GitHub::SignedIn(),
        'releases' => $releases,
        'runs' => GitHub::Runs($repo, $tag, 10, $fresh),
        'problem' => GitHub::$problem,
    ]);
}

if ($path === '/api/jobs')
{
    $root = project_path($projects, (string)($_GET['path'] ?? ''));
    json_out(['jobs' => $jobs->List($root, 10)]);
}

if (preg_match('~^/api/jobs/([0-9]{8}-[0-9]{6}-[0-9a-f]{6})$~', $path, $m))
{
    $job = release_job($jobs, $projects, $m[1]);
    json_out(array_diff_key($jobs->Get($m[1], max(0, (int)($_GET['from'] ?? 0))), ['steps' => 1]));
}

if ($path === '/api/batch')
{
    $id = (string)($_GET['id'] ?? '');
    $batch = $id === '' ? $batches->Latest() : $batches->Get($id);
    if ($batch === null && $id !== '')
        json_out(['error' => 'No such batch.'], 404);
    json_out(['batch' => $batch]);
}

if ($path === '/api/release/state')
{
    $job = release_job($jobs, $projects, (string)($_GET['id'] ?? ''));
    json_out(Release::State($job['project'], $job['tag'], $job['startHead'] ?? null) + ['tag' => $job['tag']]);
}

if ($path === '/' || $path === '/index.php' || $path === '/open')
{
    $page = dirname(__DIR__) . '/build/index.php';
    if (!is_file($page))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Content-Security-Policy: default-src \'self\'; img-src \'self\' data:; style-src \'self\'; script-src \'self\'');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')->Execute();
    exit;
}

http_response_code(404);
echo 'Not found';
