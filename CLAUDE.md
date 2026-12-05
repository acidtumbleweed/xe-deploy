# xe-deploy: notes for Claude

A phpxe-desktop app that follows projects and releases them (README.md has what it does). PHP 8.2+, phpxe templates
(pages/, components/ → build/ by `composer build`), one plain JS module (public/js/deploy.js). No framework, no database
of its own: settings.json in its data folder.

- **Security**: POSTs need header `X-Xe-Deploy: 1` and a local Host; every path must be on `Projects::List()` (`Known`).
  Programs are argv lists (`Proc::Run`, job steps), never a shell. The only text from people that reaches a program is
  the release notes (an argument to `git tag -m` / `gh release`).
- **Projects** = xe-developer's `projects` table (its SQLite beside our data folder, `Projects::XeDeveloperDb`, read
  with `PRAGMA query_only`: never write it) + setting `projects`; removing one of xe-developer's = setting `hidden`.
- **Recipe** (`Recipe::For`): version files (kinds json | cargo | regex; `Write()` replaces only the version's bytes,
  plus the crate's `Cargo.lock` entry), checks, tag prefix, branch, the tag workflow (secrets: `secrets.X || …` =
  optional). `xe-deploy.json` overrides. A new kind of project = a branch in `Detect()`/`DetectChecks()` + README table.
- **Release** = `Plan()` (fetches, changes nothing; `error` blocks, `warn` doesn't) → `Steps()` (a `Jobs` job:
  checks, bin/step.php bump, commit only `Files()`, annotated tag, push branch then tag, `gh release create` only
  without a workflow). `State()/Undo()` never touch a tag that's on GitHub or one that can't be checked, and undo only
  a "Release <tag>" commit sitting straight on the job's `startHead`. Keep those rules.
- **Our own scripts** (bin/job.php, bin/step.php) start with `Proc::Script()`: the built app keeps its code in a phar
  (`build.protect` pack), which PHP can't run as a script file; never `[PHP_BINARY, $file]`.
- **GitHub** = `GitHub` (`gh api` when signed in, else the public API through `Http`; answers cached `FRESH` seconds in
  the cache folder; `$problem` says why nothing came back, e.g. the signed-out rate limit). Tests set `GitHub::$api`.
- Opening a folder: `install.openUrl` = `/open?path={path}`, so `xe-deploy <folder>` (xe-developer's Release button)
  opens it; the page adds it with a POST (a GET never changes anything).
- Tests (must stay green): `composer test` (tests/run.php: real git repositories with bare origins mapped from
  github.com addresses by `url.*.insteadOf`, HOME in a temp folder, real jobs). Browser checks:
  `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8180 -t public` + Playwright; the built app: `phpxe-desktop build . -o
  /tmp/x`, xvfb-run with `~/.local/share/com.acidtumbleweed.xedeploy/.install-declined`, then drive its server with
  the PHPXE_TOKEN from the php process's environment.
