# xe-deploy

Follow your projects and release them without typing git commands. xe-deploy is a
[phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) app: one file that carries its own PHP.

**Get it:** install it from xe-market, or download `xe-deploy-linux-x86_64` (or `-aarch64`) from the
[latest release](https://github.com/acidtumbleweed/xe-deploy/releases/latest), make it executable and run it:

```bash
chmod +x xe-deploy-linux-x86_64 && ./xe-deploy-linux-x86_64
```

![All your projects: what's changed since each one's last release](docs/screenshots/projects.png)

| | |
|---|---|
| ![A project: its releases, builds and what's waiting](docs/screenshots/project.png) | ![Releasing: the version, the notes, and every check first](docs/screenshots/release.png) |

It needs `git`. For private repositories, the repository's secrets and adding your notes to a release, it also uses
GitHub's [`gh`](https://cli.github.com/) signed in (`gh auth login`).

## What it shows

- **All projects**: every app you've opened in **xe-developer** (read from its own list, never changed) and any folder
  you add here. For each one: its version, its last release, the commits since then, uncommitted changes, commits not
  pushed or not pulled, and its last commit.
- **A project**: the commits that would go into the next release, what's uncommitted, how it's released (below), its
  GitHub releases (with their files and download counts) and its GitHub Actions builds.
- **A "To push" widget** on **xe-widget**'s board (when xe-widget runs and you allowed xe-deploy there): the projects
  with commits not on their remote, a branch with no upstream, or uncommitted changes, the most first; "Everything is
  pushed" when there's nothing. It's sent each time the project list changes; a click on it opens xe-deploy.

xe-developer opens a project here with its 🚀 Release button (it runs `xe-deploy <folder>`).

## Releasing

**🚀 Release…** asks for the version (the next patch, minor or major, or your own; a version already in the files but
not tagged yet comes first) and the release notes (drafted from the commits since the last release). Then it checks,
changing nothing but a `git fetch`:

- it's on the main branch, with nothing uncommitted, and not behind GitHub;
- the version is newer than the last release, and its tag is taken neither here nor on GitHub;
- the version files agree (if they don't, the release sets them all);
- what GitHub will do with the tag: the workflow that builds the release, and whether the secrets it reads are set
  (a missing `PHPXE_SIGNING_KEY` means an unsigned release that xe-market won't install).

**Release vX** then runs, showing each step and what it printed:

1. the project's checks (its tests: you can untick them);
2. the version into its files, and `git commit -m "Release vX"` of only those files;
3. `git tag -a vX` with your notes as its message;
4. `git push` of the branch, then of the tag.

From there GitHub's workflow builds the release. xe-deploy follows the build until the release appears, then puts your
notes at the top of it. A project without a tag workflow gets a GitHub release made by `gh release create` (notes,
no files). The notes are marked (`<!-- changes -->` … `<!-- /changes -->`, invisible on GitHub) so xe-market shows
them as that version's changes.

If something fails before the push, nothing reached GitHub: **Undo it here** deletes the tag and takes back the release
commit (and only that commit). If the push itself failed (offline, signed out), **Push again**. A tag that's on GitHub
is never taken back: release the next version instead.

### Several at once

After a change that touches every app (a new phpxe, say), **🚀 Release several…** on the All projects page lists every
project with something new, each ticked, with its suggested version and the same checks as above (every project is
fetched at once). Untick the ones to leave out, change a version, open a row to edit its notes, and **Release N
projects**. They're released one after another, each exactly like a single release (its own job: the project's page
shows it, with Undo and Push again if it stopped); a failing one doesn't stop the next. The box on the All projects
page follows them, then each one's build on GitHub until its release appears. **Stop** ends the release it's on and
leaves the rest unreleased.

## Signing keys

**🔑 Signing keys** (in the sidebar) looks after the keys releases are signed with (phpxe-desktop's README "Signing"
and "A backup key"):

- **The main key** (`~/.config/phpxe-desktop/signing.key`; on Windows `%APPDATA%\phpxe-desktop\signing.key`): make it
  once, then **Save the main key** to a drive.
- **The backup key**: **Make the backup key here** creates it straight on a drive. It's never kept on this computer.
  Its job is to vouch for a new main key if the main one is lost or leaked: **Replace the main key…** opens the backup
  from the drive, moves the old key aside, makes a new one and writes the backup's word for it. A plain `backup.key`
  made earlier with `phpxe-desktop key new` shows up with **Encrypt backup.key**: it's encrypted, checked, and then the
  plain file is deleted.
- **Drives**: USB drives show up by themselves (on Linux what's mounted under /media and /run/media, on Windows the
  removable and USB volumes; **Use another folder…** for anything else). Copies go in a
  `phpxe-keys/` folder, always encrypted with a passphrase you choose (Argon2id + XSalsa20-Poly1305; the passphrase is
  never stored). Next to them go the public keys, a README and `decrypt-key.php`, to open them without xe-deploy.
  **Copy to…** puts the same encrypted files on a second drive. **Put the main key back** restores it on a new
  computer.
- **🔐 Drive vault**: the same drive can hold the encrypted vault every xe app shares, kept by xe-agent (its README
  "Drive vault"): one password for the whole vault, typed in xe-agent's own window, never in xe-deploy. **Save the main
  key to the vault**, **Make the backup key in the vault** (it gets a password of its own as well, by default),
  **Main/Backup key into the vault** for a `phpxe-keys` copy already on a drive, **Copy to…** another drive's vault,
  **Put the main key back** and **Replace the main key…** from it. Items `xe-deploy/signing-key` and
  `xe-deploy/backup-key` (the seed, public key and endorsements). Opening them needs xe-agent; the `phpxe-keys` copies
  don't, so keep one of those too.
- **GitHub**: every project whose release workflow reads `PHPXE_SIGNING_KEY` is listed, showing whether the secret is
  set. **Set the secret** runs `gh secret set` (the key goes to gh on its input, never on a command line). After a
  replacement it also sets the variable `PHPXE_SIGNING_ENDORSEMENTS`. Without gh, **Copy the main key** puts it on the
  clipboard so you can paste it into GitHub's form.
- **For your listings**: the `"keys": [main, backup]` line for xe-market listings.

A release whose workflow can't see `PHPXE_SIGNING_KEY`, or whose `build.protect` isn't `pack`, is refused by the
checks: xe-market's default list installs only signed, packed apps.

## How it finds the version

| File | What it changes |
|---|---|
| `phpxe-desktop.json`, `package.json`, `composer.json` | the top-level `"version"` |
| `Cargo.toml` (at the top or one folder down, like `launcher/`) | `[package] version`, and that package in the `Cargo.lock` beside it |
| `src/Config.php` | `const VERSION = '…'` (xepress) |

Only the version itself changes: the rest of each file stays byte for byte. With none of these (a Composer library
like phpxe, whose version Packagist reads from the tags) **the tag is the version**: the last tag is shown as the
version, the first release suggests 0.1.0, and a release only tags and pushes (no version commit). The checks are the project's
`composer test`, `cargo test`, `npm test`, or `php tests/run.php`. Releases are tagged `v<version>`.

Opened from the desktop's menu, xe-deploy doesn't get what your shell's start-up files add to the PATH, so it adds the
usual per-user folders itself when they exist: `~/.local/bin`, Composer's global bin, Rust's `~/.cargo/bin` (or
`$CARGO_HOME/bin`), `~/go/bin`, `~/.deno/bin` and `~/.bun/bin`. A tool installed anywhere else needs a link in one of them.
A check whose program isn't on this computer at all (no Rust here) is shown unticked and left out, with a warning that
names the GitHub workflow that runs the same command after the push, if one does (phpxe-desktop's ci.yml runs `cargo test`).
A `composer test` check gets a `composer install` step before it when the project's `vendor/` is missing (a fresh clone) or
behind its `composer.lock` (you pulled a merge or a phpxe update that added or moved a package), so the tests run against
the packages the lock names; the plan says so.

An `xe-deploy.json` at the project's top changes any of this:

```json
{
    "tagPrefix": "v",
    "branch": "main",
    "versionFiles": [{ "file": "src/Version.php", "pattern": "VERSION = '([^']+)'" }],
    "checks": [{ "label": "Tests", "run": "composer test", "cwd": "" }],
    "noDetect": false
}
```

`versionFiles` are added to the ones found (a `pattern`'s first group is the version), `checks` replace the ones found,
and `noDetect: true` turns finding them off.

## Developing

```bash
composer install && composer build
composer test
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8180 -t public
```

In a browser it keeps its data in `storage/`; `XEDEPLOY_XEDEV_DB` points it at an xe-developer database.

**Both systems.** xe-deploy runs on Linux and on Windows (the `xe-deploy-windows-x86_64.exe` release file, installed
like any app by phpxe-desktop's install.ps1 or xe-market). Everything it starts (git, gh, composer, cargo, the release
jobs) is found on your PATH as on Linux, plus phpxe-desktop's `bin` folder, Composer's global `vendor\bin` and the
toolchain folders under your profile (`.cargo\bin`, `go\bin`, …); `.cmd` and `.bat` programs work (Composer's shim,
say). Release jobs are started through phpxe-desktop on Windows (a program PHP starts itself there ends with the app)
and stopped with their whole process tree. Drives are the removable and USB volumes. xe-developer's project list is
read from `%APPDATA%\com.acidtumbleweed.xedeveloper`.

**Releasing from Windows.** The check before a release runs the project's tests (`composer test`) on this computer, so
they have to pass on Windows: composer.json scripts say `@php …` (there is no `php` command; xe-deploy also puts the
PHP registered with phpxe-desktop on the PATH of what it runs), and the tests need no shell, `/proc` or POSIX file
modes. The Windows files themselves are built by the release workflow's Linux runner, so nothing is compiled here.
If `git`, `gh` or Composer can't reach the internet, or Composer fails writing a zip, it's usually a firewall or
antivirus deciding per program: see [phpxe-desktop's Windows guide](https://github.com/acidtumbleweed/phpxe-desktop/blob/main/docs/WINDOWS.md#security-software).

Releases of
xe-deploy itself are built by `.github/workflows/release.yml` on a pushed `v<version>` tag (`bin/release.sh`, signed
with the repository secret `PHPXE_SIGNING_KEY`), so xe-deploy can release itself.

`bin/release.sh` (copied into each app) makes one file per kind of build, each with its `.sha256` and `.sig`:
`<command>-linux-<arch>` (PHP inside), `<command>-fetched-linux-<arch>` (the app alone; phpxe-desktop fetches a
shared static PHP from phpxe-runtimes the first time, 0.5.21 or newer) and `<command>-system-linux-<arch>` (the
computer's own PHP). `"builds": ["bundled", "fetched"]` in a project's xe-deploy.json (or env `BUILDS`) limits them;
xe-market lists the kinds a release offers and lets people pick, or switch an installed app. On the x86_64 runner it
also makes the Windows files, `<command>-windows-x86_64.exe` (PHP for Windows inside; what phpxe-desktop's install.ps1
and xe-market on Windows download) and `<command>-fetched-windows-x86_64.exe`, with a phpxe-desktop that builds for
other systems (`build --target`, releases after 0.5.34) and a runtimes index with a Windows PHP; `"windows": false` (or env
`WINDOWS=0`) leaves them out. The check warns when a project's bin/release.sh is an older copy without them.
