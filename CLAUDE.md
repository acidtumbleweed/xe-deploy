# xe-deploy: notes for Claude

A phpxe-desktop app that follows projects and releases them (README.md has what it does). PHP 8.2+, phpxe templates
(pages/, components/ → build/ by `composer build`), one plain JS module (public/js/deploy.js). No framework, no database
of its own: settings.json in its data folder.

- **Security**: POSTs need header `X-Xe-Deploy: 1` and a local Host; every path must be on `Projects::List()` (`Known`).
  Programs are argv lists (`Proc::Run`, job steps), never a shell, started by their full path on `Proc::Env()`'s PATH
  (which adds ~/.cargo/bin and the other per-user tool folders that exist; proc_open would look a bare name up on our
  own short PATH: "Couldn't start cargo" from the desktop menu). The only text from people that reaches a program is
  the release notes (an argument to `git tag -m` / `gh release`).
- **Both systems** (Linux and Windows; `Phpxe\Desktop\Places` from phpxe-desktop says which and where the folders
  are): `Proc::Env()` keeps Windows' `Path` spelling (read it with `Proc::Path($env)`, never `$env['PATH']`), joins
  with PATH_SEPARATOR and adds `Places::BinDir()` + `%APPDATA%\Composer\vendor\bin` there, and on Windows the
  registered PHP's folder (`Proc::RegisteredPhp()` = runtimes.json's default, else this app's own) when nothing on
  the PATH answers to php: a project's `composer test` and Composer's .bat proxies call `php` (our own composer.json
  scripts say `@php`); a folder given from
  outside (`xe-deploy <folder>` = /open?path=) goes through `Projects::Plain` first (launchers before phpxe-desktop
  0.5.36 sent Windows paths as `\\?\C:\…`, which realpath refuses); `Proc::Which` tries
  .exe/.cmd/.bat and `Places::Runs`; `Proc::Run` reads the pipe without stream_select on Windows (it can't select a
  pipe); `Proc::Detach` (what `Jobs::Spawn` uses) = `setsid -f` on Linux, `Desktop::Start` inside the app on Windows
  (a process PHP starts there dies with the app's job object), else proc_open `bypass_shell` + `create_process_group`;
  `Jobs::Alive` = /proc or `tasklist`, `Jobs::Kill` = the group's signal or `taskkill /T /F`; `/dev/null` is
  `Places::Null()` (bin/job.php has no autoload: it spells NUL itself). Paths trimmed with `rtrim(…, '/\\')`.
  Nothing else is Linux-only; keep it that way (no `setsid`, `stty`, `/proc`, `~/.config` outside a Places branch).
- **Projects** = xe-developer's `projects` table (its SQLite beside our data folder, `Projects::XeDeveloperDb`, read
  with `SQLite3` read-only + `PRAGMA query_only`: never write it; not PDO, the bundled bulk PHP has no pdo_sqlite) + setting `projects`; removing one of xe-developer's = setting `hidden`.
- **Recipe** (`Recipe::For`): version files (kinds json | cargo | regex; `Write()` replaces only the version's bytes,
  plus the crate's `Cargo.lock` entry), checks, tag prefix, branch, the tag workflow (secrets: `secrets.X || …` =
  optional). `xe-deploy.json` overrides. No version files = tag-only (`Overview` `tagOnly`: version = the last tag, first
  release 0.1.0, `bump` false, so no commit): Composer libraries like phpxe. A new kind of project = a branch in `Detect()`/`DetectChecks()` + README table.
- A check's program not on this computer = `missing` (+ `github` = the workflow that runs the same command,
  `Recipe::RunsOnGitHub`): offered unticked, a `warn` in Plan(), never a step. A missing tool is no reason to block a release.
- **Release** = `Plan()` (fetches, changes nothing; `error` blocks, `warn` doesn't) → `Steps()` (a `Jobs` job:
  checks (a `composer` check is preceded by `composer install` when `Release::ComposerInstallReason` says vendor/ is
  missing or behind composer.lock: packages compared by name + dist/source reference, else version), bin/step.php bump, commit only `Files()`, annotated tag, push branch then tag, `gh release create` only
  without a workflow). Notes on GitHub go through `Marked()` (xe-market's `Market::ReleaseNotes` reads between the marks). `State()/Undo()` never touch a tag that's on GitHub or one that can't be checked, and undo only
  a "Release <tag>" commit sitting straight on the job's `startHead`. Keep those rules.
- **Several at once** = `Batch` (src/Batch.php, bin/batch.php): `Plans()` = one `Git::FetchMany` (every project at
  once) then `Release::Plan(..., fetch: false)` each; `Start()` plans again, `Jobs::Queue`s an ordinary release job per
  project (meta `batch` = its id; state `queued` until it runs, `Jobs::Drop` takes one back) and spawns the runner
  (`Jobs::Spawn` → `Proc::Detach`), which runs them one after another with bin/job.php as its child and goes on after a
  failure; batch-<id>.json/.pid/.exit beside the jobs, `Get()` adds each job's state and current step. `Stop()` kills
  the runner's group (`Jobs::Kill`: the group, else the pid), marks the running release stopped (`Jobs::MarkStopped`),
  drops the waiting ones. One batch at a time; a project with a release running or queued is refused. GET /api/batch,
  POST /api/batch/plan|release|stop; the dialog `[data-batch]` + `followBatch()` on the All projects page (deploy.js).
- **Our own scripts** (bin/job.php, bin/step.php, bin/batch.php) start with `Proc::Script()`: the built app keeps its code in a phar
  (`build.protect` pack), which PHP can't run as a script file; never `[PHP_BINARY, $file]`.
- **GitHub** = `GitHub` (`gh api` when signed in, else the public API through `Http`; answers cached `FRESH` seconds in
  the cache folder; `$problem` says why nothing came back, e.g. the signed-out rate limit). Tests set `GitHub::$api`.
- **Keys** = `Keys` (page 🔑 Signing keys, GET /api/keys, POST /api/keys/*): phpxe-desktop's key file format (hex seed
  0600 + .pub + .endorsements); drive copies only encrypted (`Encrypt/Decrypt`: Argon2id + secretbox, format `HEADER`,
  cost in the file) in `<drive>/phpxe-keys/` + README + decrypt-key.php; the backup key is made on the drive and only
  decrypted in memory (`Replace` = endorse a new main key, `Endorse()` = phpxe-desktop's endorsement message). Never
  over a key (`WriteNew` = fopen x, `Put` = temp + rename). Passphrases never stored. `ToGitHub` = `gh secret set` with
  the key on stdin (never argv) + `gh variable set` for endorsements. Drives = /proc/mounts under /run/media, /media
  (Linux) or, on Windows, PowerShell's removable (DriveType 2) and USB-disk volumes (`Keys::WindowsDrives`, lines
  `D:|LABEL`; tests feed `$mounts` either text). Key folders are joined with `Keys::Under()` (`D:\phpxe-keys`). The
  key file = `Places::ToolConfig()/signing.key`. decrypt-key.php takes the key file to write as its second argument.
  **Drive vault** (region in Keys, xe-agent's `Vault*` client in lib/XeAgent.php, copied from xe-agent): items
  `VAULT_ITEMS` with data `VAULT_FORMAT` JSON {seed, public, endorsements}, public key also in the label; the vault's
  password is typed in xe-agent's window only; seeds only pass through memory; `Keys::$vault` = the connector (index.php),
  tests use a fake; POST /api/keys/vault/* call `set_time_limit(0)` (they wait for the person).
  Tests: `$keyFile`, `$mounts`, `$root`, `$gh`, `$vault`; the test also signs/verifies with the real phpxe-desktop when present.
- **Releases are signed and packed**: Plan() errors on a missing PHPXE_SIGNING_KEY secret and on build.protect ≠ pack;
  bin/release.sh refuses both on GitHub Actions.
- **Every kind of build**: bin/release.sh (the copy apps share) makes bundled `<cmd>-linux-<arch>`, fetched
  `<cmd>-fetched-linux-<arch>` (skipped when phpxe-desktop is older than 0.5.21) and system `<cmd>-system-linux-<arch>`,
  each with .sha256/.sig; xe-deploy.json `builds` (or env BUILDS) picks them. xe-market's listing `builds` names them.
  The x86_64 runner also builds the Windows files (`<cmd>-windows-x86_64.exe`, `<cmd>-fetched-windows-x86_64.exe`) with
  `build --target x86_64-windows` when the tool's `--help` knows `--target` (skipped with a note otherwise, or when the
  runtimes index has no Windows PHP of that minor); xe-deploy.json `windows: false` / env WINDOWS=0 turns them off;
  release.yml's notes mention them. Plan() warns when a project's script lacks `-windows-`. The script and workflow are
  copied into xe-developer's templates/release and every app: change them here first, then copy.
- **Widget** = `Widget` ("To push" on xe-widget's board; client = lib/XeWidget.php, copied from xe-widget's
  client/): `Update()` from GET /api/projects in desktop mode only, sent only when the content hash changed
  (cache `widget.sha1`), every project string escaped, never throws. Keep the copy in step with xe-widget.
- Opening a folder: `install.openUrl` = `/open?path={path}`, so `xe-deploy <folder>` (xe-developer's Release button)
  opens it; the page adds it with a POST (a GET never changes anything).
- Tests (must stay green): `composer test` (tests/run.php: real git repositories with bare origins mapped from
  github.com addresses by `url.*.insteadOf`, HOME in a temp folder, real jobs; on Windows too: USERPROFILE/APPDATA/LOCALAPPDATA/ProgramData/ProgramFiles point under the temp folder as HOME/XDG_* do, and the run stops before any test when `Places::ToolConfig()`/`AppsDir()` aren't under it (a test must never touch this computer's phpxe-desktop); a test that needs a POSIX shell or Linux's layout is declared with `linux_test()` and left out on Windows, counted in the summary). Browser checks:
  `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8180 -t public` + Playwright; the built app: `phpxe-desktop build . -o
  /tmp/x`, xvfb-run with `~/.local/share/com.acidtumbleweed.xedeploy/.install-declined`, then drive its server with
  the PHPXE_TOKEN from the php process's environment.
- **The phpxe-desktop PHP library comes from composer.lock**, not from the untracked vendor/ folder: a change that needs newer
  `php/src` code (`Places`, `Desktop::Start`…) needs `composer update acidtumbleweed/phpxe-desktop` and the lock committed
  before the release, else the built app throws "Class … not found" while the checkout works.
