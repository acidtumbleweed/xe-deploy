#!/usr/bin/env bash
# Builds this app as one file people can download and run: <command>-linux-<arch> + .sha256 in dist/release/.
# It carries its own PHP (a static build from static-php.dev), so nothing needs installing to run it.
#
#   bin/release.sh [version]     version = the tag without "v": must match phpxe-desktop.json's "version"
#
# Environment: PHPXE_DESKTOP = the phpxe-desktop program (default: the one on PATH); RUNTIME = a runtime already in
# phpxe-desktop's store to bundle instead of downloading one; PHP_MINOR = the PHP to download (default 8.3);
# PHP_SETS = the static-php.dev sets to try, in order (default "common bulk": the first with every extension);
# PHPXE_SIGNING_KEY = your signing key (the hex in ~/.config/phpxe-desktop/signing.key): the file gets a .sig
# (required on GitHub Actions, as is build.protect "pack").
# The code is protected as phpxe-desktop.json's build.protect says.
# Used by .github/workflows/release.yml; works the same on your own computer.
set -euo pipefail
cd "$(dirname "$0")/.."

tool=${PHPXE_DESKTOP:-phpxe-desktop}
minor=${PHP_MINOR:-8.3}
arch=$(uname -m)
static=https://dl.static-php.dev/static-php-cli/

manifest() { php -r 'echo json_decode(file_get_contents("phpxe-desktop.json"), true)[$argv[1]] ?? "";' "$1"; }
name=$(manifest name)
version=$(manifest version)
command=$(php -r '$m = json_decode(file_get_contents("phpxe-desktop.json"), true); echo $m["install"]["command"] ?? trim(preg_replace("~[^a-z0-9]+~", "-", strtolower($m["name"])), "-");')

if [ -n "${1:-}" ] && [ "$1" != "$version" ]; then
    echo "phpxe-desktop.json says version $version, the tag says $1: change one of them." >&2
    exit 1
fi

# A release for people (GitHub Actions, or RELEASE_STRICT=1) must be signed and carry its code packed: xe-market's
# default list installs nothing else. PHPXE_ALLOW_UNSIGNED=1 / PHPXE_ALLOW_UNPACKED=1 let a test build through.
if [ -n "${GITHUB_ACTIONS:-}" ] || [ -n "${RELEASE_STRICT:-}" ]; then
    if [ -z "${PHPXE_SIGNING_KEY:-}" ] && [ -z "${PHPXE_ALLOW_UNSIGNED:-}" ]; then
        echo "No PHPXE_SIGNING_KEY: add your signing key as the repository secret PHPXE_SIGNING_KEY (xe-deploy → Keys does it), then release again." >&2
        exit 1
    fi
    protect=$(php -r 'echo json_decode(file_get_contents("phpxe-desktop.json"), true)["build"]["protect"] ?? "none";')
    if [ "$protect" != pack ] && [ -z "${PHPXE_ALLOW_UNPACKED:-}" ]; then
        echo "phpxe-desktop.json's build.protect is \"$protect\": releases carry their code packed (\"pack\")." >&2
        exit 1
    fi
fi

[ -d vendor ] || composer install --no-dev --no-progress --no-interaction

runtime=${RUNTIME:-}
if [ -z "$runtime" ]; then
    # static-php.dev's sets: "common" (small) lacks some extensions (sodium…), "bulk" has most. The first set whose
    # PHP has every extension phpxe-desktop.json asks for is the one bundled (PHP_SETS="bulk" to force one).
    need=$(php -r 'echo implode(" ", array_map("strtolower", json_decode(file_get_contents("phpxe-desktop.json"), true)["php"]["extensions"] ?? []));')
    work=$(mktemp -d)
    trap 'rm -rf "$work"' EXIT
    for set in ${PHP_SETS:-common bulk}; do
        file=$(curl -fsSL "$static$set/" | grep -o "php-$minor\.[0-9]*-cli-linux-$arch\.tar\.gz" | sort -uV | tail -1)
        [ -n "$file" ] || { echo "static-php.dev's $set set has no PHP $minor for $arch."; continue; }
        echo "Downloading $set/$file"
        rm -rf "$work/unpacked" "$work/runtime"
        mkdir -p "$work/unpacked" "$work/runtime/bin"
        curl -fsSL -o "$work/$file" "$static$set/$file"
        tar -xzf "$work/$file" -C "$work/unpacked"
        php_bin=$(find "$work/unpacked" -type f -name php | head -1)
        [ -n "$php_bin" ] || { echo "There's no php in $set/$file."; continue; }
        install -m 755 "$php_bin" "$work/runtime/bin/php"
        "$work/runtime/bin/php" -n -r 'echo json_encode(["version" => PHP_VERSION, "extensions" => array_map("strtolower", get_loaded_extensions()), "kind" => "static", "target" => php_uname("m") . "-linux"], JSON_PRETTY_PRINT), "\n";' > "$work/runtime/runtime.json"
        missing=$("$work/runtime/bin/php" -n -r '$have = array_map("strtolower", get_loaded_extensions()); echo implode(" ", array_diff(array_filter(explode(" ", $argv[1] ?? "")), $have, ["json"]));' "$need")
        if [ -z "$missing" ]; then
            runtime="php-$minor-release"
            break
        fi
        echo "The $set PHP lacks: $missing"
    done
    [ -n "$runtime" ] || { echo "No PHP $minor from static-php.dev has every extension the app needs ($need)." >&2; exit 1; }
    "$tool" runtime import "$work/runtime" --name "$runtime"
fi

out="dist/release/$command-linux-$arch"
mkdir -p dist/release
"$tool" build . --mode bundled --runtime "$runtime" -o "$out"
(cd dist/release && sha256sum "$(basename "$out")" > "$(basename "$out").sha256")
if [ -n "${PHPXE_SIGNING_KEY:-}" ]; then
    "$tool" sign "$out" --key env
else
    rm -f "$out.sig"
    echo "Not signed (no PHPXE_SIGNING_KEY)."
fi
echo "$name $version: $out"
