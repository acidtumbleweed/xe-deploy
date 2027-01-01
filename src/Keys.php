<?php

namespace XeDeploy;

use Phpxe\Desktop\Places;

/**
 * The signing keys phpxe-desktop releases are signed with (see phpxe-desktop's README "Signing" and "A backup key"):
 *
 * - the **main key** = phpxe-desktop's own key file (~/.config/phpxe-desktop/signing.key, on Windows
 *   %APPDATA%\phpxe-desktop\signing.key: the 32-byte Ed25519 seed in hex, 0600, + signing.pub,
 *   + signing.key.endorsements), which CI gets as the secret PHPXE_SIGNING_KEY;
 * - the **backup key**, made straight onto a drive and never kept on this computer, which can vouch for a new main key.
 *
 * Copies on drives are always encrypted with a passphrase (Argon2id + XSalsa20-Poly1305, libsodium) in a folder
 * `phpxe-keys/` with the public keys, a README and decrypt-key.php, so they can be opened without xe-deploy.
 * Nothing here ever overwrites a key. Passphrases are never stored. Tests set $keyFile, $mounts and $gh.
 * Drives: on Linux the mount points under /run/media and /media (/proc/mounts), on Windows the removable and USB
 * volumes (asked of Windows through PowerShell).
 */
final class Keys
{
    public const FOLDER = 'phpxe-keys';
    public const HEADER = 'xe-deploy encrypted key v1';
    public const ENDORSE_HEADER = 'phpxe-desktop key endorsement v1';
    public const SECRET = 'PHPXE_SIGNING_KEY';
    public const VARIABLE = 'PHPXE_SIGNING_ENDORSEMENTS';
    public const MIN_PASSPHRASE = 10;
    /** Argon2id cost for drive copies: strong, and the numbers are in the file, so they can change later. */
    public const OPS = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
    public const MEM = 128 * 1024 * 1024;

    public static ?string $keyFile = null;
    /** Tests: a /proc/mounts-like text (Linux), or the lines PowerShell would print (Windows: `D:|LABEL`). */
    public static ?string $mounts = null;
    /** Tests: where /run/media and /media are. */
    public static string $root = '';
    /** Tests: fn(array $argv, ?string $stdin): array{code, out} instead of running gh. */
    public static ?\Closure $gh = null;

    /** phpxe-desktop's signing key file. */
    public static function KeyFile(): string
    {
        if (self::$keyFile !== null)
            return self::$keyFile;
        return Places::ToolConfig() . Places::Sep() . 'signing.key';
    }

    public static function PubFile(string $keyFile): string
    {
        return preg_replace('~\.key$~', '', $keyFile) . '.pub';
    }

    public static function ValidPublic(string $k): bool
    {
        return (bool)preg_match('~^[0-9a-f]{64}$~', $k);
    }

    /** The public key (hex) of a seed (hex). */
    public static function PublicOf(string $seedHex): string
    {
        $seed = self::Seed($seedHex);
        return bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
    }

    private static function Seed(string $hex): string
    {
        $hex = strtolower(trim($hex));
        if (!preg_match('~^[0-9a-f]{64}$~', $hex))
            throw new \RuntimeException('That isn\'t a signing key (64 hex characters).');
        return hex2bin($hex);
    }

    /** The main key: ['file', 'exists', 'public', 'endorsements' (lines), 'problem']. */
    public static function Main(): array
    {
        $file = self::KeyFile();
        $out = ['file' => $file, 'exists' => is_file($file), 'public' => null, 'endorsements' => [], 'problem' => null];
        if (!$out['exists'])
            return $out;
        $text = @file_get_contents($file);
        try
        {
            $out['public'] = self::PublicOf((string)$text);
        }
        catch (\RuntimeException $e)
        {
            $out['problem'] = $text === false ? 'It can\'t be read.' : $e->getMessage();
        }
        $out['endorsements'] = self::Endorsements($file, (string)$out['public']);
        return $out;
    }

    /** The endorsement lines beside a key file that really vouch for $public. */
    public static function Endorsements(string $keyFile, string $public): array
    {
        $lines = [];
        foreach (preg_split('~\R~', (string)@file_get_contents("$keyFile.endorsements")) as $l)
            if (($l = trim($l)) !== '' && self::CheckEndorsement($l, $public) !== null)
                $lines[] = $l;
        return array_values(array_unique($lines));
    }

    /** The key that vouches for $public in an `endorsed-by <key> <sig>` line, or null. */
    public static function CheckEndorsement(string $line, string $public): ?string
    {
        if (!preg_match('~^endorsed-by ([0-9a-f]{64}) ([0-9a-f]{128})$~', trim($line), $m) || !self::ValidPublic($public))
            return null;
        return sodium_crypto_sign_verify_detached(hex2bin($m[2]), self::ENDORSE_HEADER . "\n$public\n", hex2bin($m[1])) ? $m[1] : null;
    }

    /** A new main key (refused when there is one: a replaced key can't sign updates people's installs accept). */
    public static function MakeMain(): array
    {
        $file = self::KeyFile();
        if (file_exists($file))
            throw new \RuntimeException("There's a signing key already ($file). To replace a lost or leaked one, use \"Replace the main key\": your backup vouches for the new one.");
        self::WriteNew($file, bin2hex(random_bytes(32)));
        return self::Main();
    }

    /** Writes a key file (0600, never over one) and its .pub. */
    private static function WriteNew(string $file, string $seedHex): void
    {
        @mkdir(dirname($file), 0700, true);
        $old = umask(0077);
        $f = @fopen($file, 'x');
        umask($old);
        if ($f === false)
            throw new \RuntimeException("Couldn't create $file" . (file_exists($file) ? ': there is one already.' : '.'));
        fwrite($f, "$seedHex\n");
        fclose($f);
        chmod($file, 0600);
        file_put_contents(self::PubFile($file), self::PublicOf($seedHex) . "\n");
    }

    // region drives

    /**
     * Removable drives and other mounted media: on Linux the mount points under /run/media/<user>, /media/<user>
     * and /media; on Windows the removable volumes (sticks, cards) and the volumes of USB disks (WindowsDrives).
     * Each: ['path', 'name', 'writable', 'main' => public|null, 'backup' => public|null] (what phpxe-keys/ holds).
     */
    public static function Drives(): array
    {
        if (Places::IsWindows())
            return self::WindowsDrives();
        $text = self::$mounts ?? (string)@file_get_contents('/proc/mounts');
        $out = [];
        foreach (preg_split('~\R~', $text) as $line)
        {
            $parts = preg_split('~\s+~', trim($line));
            if (count($parts) < 2)
                continue;
            $path = preg_replace_callback('~\\\\([0-7]{3})~', fn($m) => chr(octdec($m[1])), $parts[1]);
            $rel = str_starts_with($path, self::$root . '/') ? substr($path, strlen(self::$root)) : '';
            if (!preg_match('~^/(run/media/[^/]+|media/[^/]+|media)/[^/]+$~', $rel) || isset($out[$path]) || !is_dir($path))
                continue;
            $out[$path] = self::Place($path);
        }
        return array_values($out);
    }

    /**
     * Windows: `powershell` lists the removable volumes (DriveType 2) and the volumes on USB disks (an external hard
     * disk counts as fixed), one `D:|LABEL` a line. Nothing when PowerShell isn't there or says nothing.
     */
    private static function WindowsDrives(): array
    {
        $script = "\$ErrorActionPreference = 'SilentlyContinue'\n"
            . "\$a = Get-CimInstance Win32_LogicalDisk -Filter 'DriveType=2' | ForEach-Object { \"\$(\$_.DeviceID)|\$(\$_.VolumeName)\" }\n"
            . "\$b = Get-CimInstance Win32_DiskDrive | Where-Object InterfaceType -eq 'USB'"
            . " | ForEach-Object { Get-CimAssociatedInstance \$_ -ResultClassName Win32_DiskPartition }"
            . " | ForEach-Object { Get-CimAssociatedInstance \$_ -ResultClassName Win32_LogicalDisk }"
            . " | ForEach-Object { \"\$(\$_.DeviceID)|\$(\$_.VolumeName)\" }\n"
            . "@(\$a) + @(\$b) | Sort-Object -Unique\n";
        $text = self::$mounts ?? Proc::Run(['powershell', '-NoProfile', '-NonInteractive', '-EncodedCommand', base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'))], null, 20)['out'];
        $out = [];
        foreach (preg_split('~\R~', $text) as $line)
        {
            if (!preg_match('~^([A-Za-z]):\|(.*)$~', trim($line), $m))
                continue;
            $path = strtoupper($m[1]) . ':\\';
            $label = trim($m[2]);
            if (isset($out[$path]) || !is_dir($path))
                continue;
            $out[$path] = self::Place($path, $label !== '' ? "$label (" . strtoupper($m[1]) . ':)' : strtoupper($m[1]) . ':');
        }
        return array_values($out);
    }

    /** What a folder (a drive, or one picked) holds: ['path', 'name', 'writable', 'main', 'backup']. */
    public static function Place(string $path, ?string $name = null): array
    {
        $dir = self::Under($path);
        $pub = function (string $name) use ($dir) {
            $k = trim((string)@file_get_contents("$dir/$name.pub"));
            return is_file("$dir/$name.key.enc") && self::ValidPublic($k) ? $k : null;
        };
        return ['path' => $path, 'name' => $name ?? basename($path), 'writable' => is_writable($path), 'main' => $pub('signing'), 'backup' => $pub('backup'),
            'plain' => self::PlainKeys($path)];
    }

    /** <base>/phpxe-keys (a drive's key folder), whether or not it exists. */
    private static function Under(string $base): string
    {
        $base = rtrim($base, '/\\');
        if (preg_match('~^[A-Za-z]:$~', $base))
            $base .= '\\';          // D: alone would mean "the current folder on D:"
        return $base . (str_ends_with($base, '\\') || str_ends_with($base, '/') ? '' : DIRECTORY_SEPARATOR) . self::FOLDER;
    }

    /** Unencrypted key files at the top of a folder (as `phpxe-desktop key new <drive>/backup.key` makes): name => public. */
    public static function PlainKeys(string $path): array
    {
        $out = [];
        foreach (@scandir($path) ?: [] as $f)
            if (str_ends_with($f, '.key') && is_file("$path/$f") && filesize("$path/$f") < 200)
                try
                {
                    $out[$f] = self::PublicOf((string)file_get_contents("$path/$f"));
                }
                catch (\RuntimeException)
                {
                }
        return $out;
    }

    /**
     * An unencrypted backup key on a drive (<path>/<file>, made before xe-deploy) becomes phpxe-keys/backup.key.enc:
     * encrypted, opened again to check, and only then the plain file (and its .pub) is removed. Returns its public key.
     */
    public static function EncryptPlain(string $path, string $file, string $passphrase): array
    {
        self::CheckPassphrase($passphrase);
        $base = self::Target($path);
        if (!preg_match('~^[^/\\\\]+\.key$~', $file) || !isset(self::PlainKeys($base)[$file]))
            throw new \RuntimeException("There's no key file $file there.");
        $seed = trim((string)file_get_contents("$base/$file"));
        $public = self::PublicOf($seed);
        if ($public === self::Main()['public'])
            throw new \RuntimeException("$file is your main key, not a backup: use \"Save the main key\" for it.");
        $dir = self::Folder($base);
        if (is_file("$dir/backup.key.enc") && trim((string)@file_get_contents("$dir/backup.pub")) !== $public)
            throw new \RuntimeException("$dir holds another backup key already.");
        $enc = self::Encrypt($seed, $passphrase);
        if (self::Decrypt($enc, $passphrase) !== $seed)
            throw new \RuntimeException('The encrypted copy didn\'t open again: nothing was changed.');
        self::Put("$dir/backup.key.enc", $enc, true);
        self::Put("$dir/backup.pub", "$public\n", true);
        self::Notes($dir);
        if (self::Decrypt((string)file_get_contents("$dir/backup.key.enc"), $passphrase) === $seed)
        {
            @unlink("$base/$file");
            $pub = preg_replace('~\.key$~', '.pub', "$base/$file");
            if (trim((string)@file_get_contents($pub)) === $public)
                @unlink($pub);
        }
        sodium_memzero($seed);
        return ['place' => self::Place($base), 'public' => $public];
    }

    /** A folder people chose for keys: an existing, writable directory, given as a full path (/… or D:\…). */
    private static function Target(string $path): string
    {
        $path = rtrim(trim($path), '/\\');
        if (preg_match('~^[A-Za-z]:$~', $path))
            $path .= '\\';
        if ($path === '' || !preg_match('~^(/|[A-Za-z]:\\\\)~', $path) || str_contains($path, "\0") || !is_dir($path))
            throw new \RuntimeException('Pick a drive or a folder that exists.');
        if (!is_writable($path))
            throw new \RuntimeException("$path can't be written: is the drive read-only, or not yours?");
        $real = realpath($path);
        if ($real === false)
            throw new \RuntimeException('Pick a drive or a folder that exists.');
        return $real;
    }

    // endregion

    // region encryption

    public static function Encrypt(string $seedHex, string $passphrase): string
    {
        self::CheckPassphrase($passphrase);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $passphrase, $salt, self::OPS, self::MEM, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $data = sodium_crypto_secretbox(strtolower(trim($seedHex)), $nonce, $key);
        sodium_memzero($key);
        return self::HEADER . "\npublic " . self::PublicOf($seedHex) . "\nkdf argon2id13 " . self::OPS . ' ' . self::MEM
            . "\nsalt " . bin2hex($salt) . "\nnonce " . bin2hex($nonce) . "\ndata " . bin2hex($data) . "\n";
    }

    /** The seed (hex) in an encrypted key file. Throws on a wrong passphrase or a damaged file. */
    public static function Decrypt(string $text, string $passphrase): string
    {
        $f = [];
        foreach (preg_split('~\R~', trim($text)) as $i => $l)
        {
            if ($i === 0 && $l !== self::HEADER)
                throw new \RuntimeException('That isn\'t an encrypted key file from xe-deploy.');
            if (preg_match('~^(\w+) (.+)$~', $l, $m))
                $f[$m[1]] = $m[2];
        }
        if (!preg_match('~^argon2id13 (\d+) (\d+)$~', $f['kdf'] ?? '', $kdf) || !preg_match('~^[0-9a-f]+$~', ($f['salt'] ?? '') . ($f['nonce'] ?? '') . ($f['data'] ?? 'x'))
            || (int)$kdf[2] > 1024 * 1024 * 1024)
            throw new \RuntimeException('The encrypted key file is damaged.');
        $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $passphrase, hex2bin($f['salt']), (int)$kdf[1], (int)$kdf[2], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $seed = sodium_crypto_secretbox_open(hex2bin($f['data']), hex2bin($f['nonce']), $key);
        sodium_memzero($key);
        if ($seed === false)
            throw new \RuntimeException('That passphrase doesn\'t open it.');
        if (self::PublicOf($seed) !== ($f['public'] ?? ''))
            throw new \RuntimeException('The key inside isn\'t the one the file names: it\'s damaged.');
        return $seed;
    }

    public static function CheckPassphrase(string $p): void
    {
        if (mb_strlen($p) < self::MIN_PASSPHRASE)
            throw new \RuntimeException('Use a passphrase of at least ' . self::MIN_PASSPHRASE . ' characters (a few words is good). Without it the key can\'t be opened, so keep it somewhere safe too.');
    }

    // endregion

    // region keeping keys on drives

    /** An encrypted copy of the main key in <path>/phpxe-keys (signing.key.enc + signing.pub). */
    public static function SaveMain(string $path, string $passphrase): array
    {
        $main = self::Main();
        if (!$main['exists'] || $main['public'] === null)
            throw new \RuntimeException('There\'s no main key to save: make one first.');
        $dir = self::Folder(self::Target($path));
        $existing = trim((string)@file_get_contents("$dir/signing.pub"));
        if (is_file("$dir/signing.key.enc") && $existing !== $main['public'])
            throw new \RuntimeException("$dir holds another main key ($existing): keep it, or save to another drive.");
        self::Put("$dir/signing.key.enc", self::Encrypt(trim((string)file_get_contents($main['file'])), $passphrase), true);
        self::Put("$dir/signing.pub", $main['public'] . "\n", true);
        if ($main['endorsements'])
            self::Put("$dir/signing.key.endorsements", implode("\n", $main['endorsements']) . "\n", true);
        self::Notes($dir);
        return self::Place(dirname($dir));
    }

    /**
     * A new backup key made straight onto a drive (encrypted; it's never written to this computer). Returns the
     * place and the backup's public key, which goes in every listing beside the main key.
     */
    public static function MakeBackup(string $path, string $passphrase): array
    {
        self::CheckPassphrase($passphrase);
        $dir = self::Folder(self::Target($path));
        if (file_exists("$dir/backup.key.enc"))
            throw new \RuntimeException("$dir holds a backup key already: copy that one to other drives instead of making another.");
        $seed = bin2hex(random_bytes(32));
        self::Put("$dir/backup.key.enc", self::Encrypt($seed, $passphrase));
        self::Put("$dir/backup.pub", self::PublicOf($seed) . "\n");
        $public = self::PublicOf($seed);
        sodium_memzero($seed);
        self::Notes($dir);
        return ['place' => self::Place(dirname($dir)), 'public' => $public];
    }

    /** Copies the encrypted keys of one place to another (a second drive): files as they are, nothing decrypted. */
    public static function Copy(string $from, string $to): array
    {
        $src = self::Under(self::Target($from));
        $dir = self::Folder(self::Target($to));
        if ($src === $dir)
            throw new \RuntimeException('That\'s the same place.');
        $copied = 0;
        foreach (['signing', 'backup'] as $name)
        {
            if (!is_file("$src/$name.key.enc"))
                continue;
            $pub = trim((string)file_get_contents("$src/$name.pub"));
            if (is_file("$dir/$name.key.enc") && trim((string)@file_get_contents("$dir/$name.pub")) !== $pub)
                throw new \RuntimeException("$dir holds another $name key: nothing was copied over it.");
            foreach (["$name.key.enc", "$name.pub", "$name.key.endorsements"] as $f)
                if (is_file("$src/$f"))
                    self::Put("$dir/$f", (string)file_get_contents("$src/$f"), true);
            $copied++;
        }
        if (!$copied)
            throw new \RuntimeException('There are no keys in ' . dirname($src) . '.');
        self::Notes($dir);
        return self::Place(dirname($dir));
    }

    /** Puts the main key back from a drive (a new computer, a lost disk). Never over an existing key. */
    public static function Restore(string $path, string $passphrase): array
    {
        $dir = self::Under(self::Target($path));
        $text = @file_get_contents("$dir/signing.key.enc");
        if ($text === false)
            throw new \RuntimeException("There's no main key in $dir.");
        $seed = self::Decrypt($text, $passphrase);
        $lines = is_file("$dir/signing.key.endorsements") ? preg_split('~\R~', trim((string)file_get_contents("$dir/signing.key.endorsements"))) : [];
        return self::PutBack($seed, $lines);
    }

    /** Writes a main key back (never over one), with the endorsement lines that vouch for it. */
    private static function PutBack(string $seed, array $endorsements): array
    {
        $public = self::PublicOf($seed);
        self::WriteNew(self::KeyFile(), $seed);
        $lines = array_values(array_filter(array_map('trim', $endorsements), fn($l) => $l !== '' && self::CheckEndorsement($l, $public) !== null));
        if ($lines)
            file_put_contents(self::KeyFile() . '.endorsements', implode("\n", $lines) . "\n");
        sodium_memzero($seed);
        return self::Main();
    }

    /**
     * Replaces a lost or leaked main key: opens the backup from the drive (in memory), moves the old key file aside,
     * makes a new main key and has the backup vouch for it (signing.key.endorsements). Afterwards: the secret and the
     * variable on GitHub, and the listings' keys = [new main, backup].
     */
    public static function Replace(string $path, string $passphrase): array
    {
        $dir = self::Under(self::Target($path));
        $text = @file_get_contents("$dir/backup.key.enc");
        if ($text === false)
            throw new \RuntimeException("There's no backup key in $dir.");
        return self::ReplaceWith(self::Decrypt($text, $passphrase)); // first: nothing changes if it won't open
    }

    /** Replace() with the backup's seed in hand (from a drive copy or the vault). */
    private static function ReplaceWith(string $backup): array
    {
        $file = self::KeyFile();
        $old = null;
        if (file_exists($file))
        {
            $old = "$file.replaced-" . gmdate('Ymd-His');
            foreach (['', '.endorsements'] as $ext)
                if (file_exists("$file$ext"))
                    rename("$file$ext", "$old$ext");
            if (file_exists(self::PubFile($file)))
                rename(self::PubFile($file), "$old.pub");
        }
        $seed = bin2hex(random_bytes(32));
        self::WriteNew($file, $seed);
        $line = self::Endorse($backup, self::PublicOf($seed));
        sodium_memzero($backup);
        sodium_memzero($seed);
        file_put_contents("$file.endorsements", "$line\n");
        return self::Main() + ['old' => $old];
    }

    /** The `endorsed-by …` line: the key $bySeed vouches for $public. */
    public static function Endorse(string $bySeed, string $public): string
    {
        if (!self::ValidPublic($public))
            throw new \RuntimeException('That isn\'t a public key.');
        $by = self::PublicOf($bySeed);
        if ($by === $public)
            throw new \RuntimeException('A key can\'t vouch for itself.');
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(self::Seed($bySeed)));
        $sig = sodium_crypto_sign_detached(self::ENDORSE_HEADER . "\n$public\n", $secret);
        sodium_memzero($secret);
        return "endorsed-by $by " . bin2hex($sig);
    }

    private static function Folder(string $base): string
    {
        $dir = self::Under($base);
        if (!is_dir($dir) && !@mkdir($dir, 0700))
            throw new \RuntimeException("Couldn't make $dir.");
        return $dir;
    }

    /** Writes a file by a temporary name, then renames it (a pulled drive leaves no half key). */
    private static function Put(string $file, string $content, bool $replace = false): void
    {
        if (!$replace && file_exists($file))
            throw new \RuntimeException("$file exists already.");
        $tmp = "$file.tmp-" . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content) !== strlen($content) || !@rename($tmp, $file))
        {
            @unlink($tmp);
            throw new \RuntimeException("Couldn't write $file: is the drive full or read-only?");
        }
        @chmod($file, 0600);
    }

    /** README.txt + decrypt-key.php: how to open the keys without xe-deploy. */
    private static function Notes(string $dir): void
    {
        $readme = <<<TXT
            phpxe-desktop signing keys, encrypted by xe-deploy
            ===================================================

            signing.key.enc   the MAIN key (CI signs releases with it: the GitHub secret PHPXE_SIGNING_KEY)
            backup.key.enc    the BACKUP key: if the main key is ever lost or leaked, it vouches for a new one
            *.pub             their public keys (not secret: they're in the app listings)
            signing.key.endorsements   the backup's word for the main key, when it was replaced (not secret)

            Each .enc is locked with a passphrase (Argon2id + XSalsa20-Poly1305). Without it, nobody can use them,
            and neither can you: keep the passphrase somewhere safe too (a password manager, on paper).

            With xe-deploy: Keys → "Put the main key back" / "Replace the main key".
            Without it (PHP with sodium; the script asks for the passphrase and writes the key file, never over one):

                php decrypt-key.php signing.key.enc ~/.config/phpxe-desktop/signing.key

            On Windows the key file is %APPDATA%\phpxe-desktop\signing.key:

                php decrypt-key.php signing.key.enc %APPDATA%\phpxe-desktop\signing.key

            Without a second argument the key is printed instead.

            Keep two drives with the same folder, in different places. Never put the backup key on a computer
            that's online for longer than it takes to use it.

            TXT;
        $php = <<<'PHP'
            <?php
            // Opens an xe-deploy encrypted key: php decrypt-key.php <file.key.enc> [<key file to write>]
            // Asks for the passphrase, then writes the key (64 hex characters, phpxe-desktop's key file format) to the
            // file named (never over one; its folder is made), or prints it.
            $text = @file_get_contents($argv[1] ?? '') or exit("Usage: php decrypt-key.php <file.key.enc> [<key file to write>]\n");
            $f = [];
            foreach (preg_split('~\R~', trim($text)) as $l)
                if (preg_match('~^(\w+) (.+)$~', $l, $m))
                    $f[$m[1]] = $m[2];
            [, $ops, $mem] = explode(' ', $f['kdf']);
            $tty = DIRECTORY_SEPARATOR !== '\\';      // Windows has no stty: the passphrase shows there as it's typed
            fwrite(STDERR, $tty ? 'Passphrase: ' : 'Passphrase (shown as you type): ');
            if ($tty)
                system('stty -echo 2>/dev/null');
            $pass = rtrim((string)fgets(STDIN), "\r\n");
            if ($tty)
                system('stty echo 2>/dev/null');
            fwrite(STDERR, "\n");
            $key = sodium_crypto_pwhash(32, $pass, hex2bin($f['salt']), (int)$ops, (int)$mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $seed = sodium_crypto_secretbox_open(hex2bin($f['data']), hex2bin($f['nonce']), $key);
            if ($seed === false) {
                fwrite(STDERR, "That passphrase doesn't open it.\n");
                exit(1);
            }
            if (($out = $argv[2] ?? '') === '') {
                echo $seed, "\n";
                exit(0);
            }
            @mkdir(dirname($out), 0700, true);
            $f = @fopen($out, 'x') or exit(file_exists($out) ? "$out exists already: nothing was written over it.\n" : "Couldn't create $out.\n");
            fwrite($f, "$seed\n");
            fclose($f);
            @chmod($out, 0600);
            fwrite(STDERR, "Wrote $out\n");

            PHP;
        self::Put("$dir/README.txt", $readme, true);
        self::Put("$dir/decrypt-key.php", $php, true);
    }

    // endregion

    // region the drive vault (through xe-agent)

    /*
     * The keys can also live in the drive vault every xe app shares (xe-agent keeps it: one password, typed in
     * xe-agent's own window, never here). Items: `signing-key` (the main key) and `backup-key` (the backup, with a
     * password of its own by default), each JSON {format, seed, public, endorsements}; the label names the public key,
     * so it can be read without a password. Seeds only pass through memory. phpxe-keys/ copies stay as they are.
     */
    public const VAULT_ITEMS = ['main' => 'signing-key', 'backup' => 'backup-key'];
    public const VAULT_FORMAT = 'phpxe-desktop signing key v1';
    /** fn() => xe-agent's client (or anything with Vault*), or null when it isn't running. Set by index.php and tests. */
    public static ?\Closure $vault = null;
    private static ?object $agent = null;

    private static function Agent(): ?object
    {
        if (self::$agent === null && self::$vault !== null)
            try { self::$agent = (self::$vault)(); } catch (\Throwable) { }
        return self::$agent;
    }

    /** Tests: connect again. */
    public static function ForgetAgent(): void
    {
        self::$agent = null;
    }

    /**
     * For the page: running, status (allowed | pending | blocked), message, drives (plugged in: {path, name, vault}),
     * items [{kind main|backup, public, drive, drive_name, saved, locked}].
     */
    public static function VaultState(): array
    {
        $a = self::Agent();
        if ($a === null)
            return ['running' => false, 'status' => '', 'message' => 'The drive vault is kept by xe-agent: install it from xe-market and start it.', 'drives' => [], 'items' => []];
        $out = ['running' => true, 'status' => $a->Status(), 'message' => '', 'drives' => [], 'items' => []];
        $out['message'] = match ($out['status']) {
            'allowed' => '',
            'pending' => 'Allow xe-deploy in xe-agent first (it\'s waiting in its window).',
            default => 'xe-deploy is blocked in xe-agent.',
        };
        if ($out['status'] !== 'allowed')
            return $out;
        try
        {
            $out['drives'] = $a->VaultDrives();
            $kinds = array_flip(self::VAULT_ITEMS);
            foreach ($a->VaultList() as $i)
                if (isset($kinds[$i['name']]))
                    $out['items'][] = ['kind' => $kinds[$i['name']], 'public' => preg_match('~([0-9a-f]{64})$~', (string)$i['label'], $m) ? $m[1] : null,
                        'drive' => $i['drive'], 'drive_name' => $i['drive_name'], 'saved' => $i['saved'], 'locked' => (bool)$i['locked']];
        }
        catch (\Throwable $e)
        {
            $out['message'] = $e->getMessage();
        }
        return $out;
    }

    /** The main key into the vault (a drive the person picks in xe-agent, or $drive). */
    public static function VaultSaveMain(?string $drive = null): array
    {
        $main = self::Main();
        if (!$main['exists'] || $main['public'] === null)
            throw new \RuntimeException('There\'s no main key to save: make one first.');
        $have = array_filter(self::VaultState()['items'], fn($i) => $i['kind'] === 'main' && $i['public'] !== $main['public'] && ($drive === null || $i['drive'] === $drive));
        if ($have && $drive !== null)
            throw new \RuntimeException('That vault holds another main key (' . reset($have)['public'] . '): keep it, or save to another drive.');
        $seed = trim((string)file_get_contents($main['file']));
        return self::VaultPut('main', $seed, $main['endorsements'], $drive, false);
    }

    /**
     * A new backup key made straight into the vault (never written to this computer), with a password of its own unless
     * $protect is false. Refused when a vault plugged in has one already. Returns {saved, public}.
     */
    public static function VaultMakeBackup(?string $drive = null, bool $protect = true): array
    {
        foreach (self::VaultState()['items'] as $i)
            if ($i['kind'] === 'backup')
                throw new \RuntimeException("The vault on {$i['drive_name']} holds a backup key already: copy that one to other drives instead of making another.");
        $seed = bin2hex(random_bytes(32));
        $public = self::PublicOf($seed);
        $saved = self::VaultPut('backup', $seed, [], $drive, $protect);
        return ['saved' => $saved, 'public' => $public];
    }

    /** Puts the main key back on this computer from the vault (never over one). */
    public static function VaultRestore(?string $drive = null): array
    {
        if (file_exists(self::KeyFile()))
            throw new \RuntimeException('Couldn\'t create ' . self::KeyFile() . ': there is one already.');
        $k = self::VaultGet('main', $drive);
        return self::PutBack($k['seed'], $k['endorsements']);
    }

    /** Replace() with the backup key from the vault. */
    public static function VaultReplace(?string $drive = null): array
    {
        $k = self::VaultGet('backup', $drive);
        return self::ReplaceWith($k['seed']);
    }

    /** Copies a key from one vault to another (two windows in xe-agent: open one, then the other). */
    public static function VaultCopy(string $kind, string $from, string $to): array
    {
        if ($from === $to)
            throw new \RuntimeException('That\'s the same drive.');
        $k = self::VaultGet($kind, $from);
        $locked = (bool)array_filter(self::VaultState()['items'], fn($i) => $i['kind'] === $kind && $i['drive'] === $from && $i['locked']);
        return self::VaultPut($kind, $k['seed'], $k['endorsements'], $to, $locked);
    }

    /** A phpxe-keys/ copy (opened with its passphrase) into the vault. The phpxe-keys/ files stay. */
    public static function IntoVault(string $path, string $kind, string $passphrase, ?string $drive = null): array
    {
        $dir = self::Under(self::Target($path));
        $file = $kind === 'main' ? "$dir/signing.key.enc" : ($kind === 'backup' ? "$dir/backup.key.enc" : throw new \RuntimeException('Main or backup?'));
        $text = @file_get_contents($file);
        if ($text === false)
            throw new \RuntimeException("There's no $kind key in $dir.");
        $seed = self::Decrypt($text, $passphrase);
        $lines = $kind === 'main' && is_file("$dir/signing.key.endorsements") ? preg_split('~\R~', trim((string)file_get_contents("$dir/signing.key.endorsements"))) : [];
        return self::VaultPut($kind, $seed, $lines, $drive, $kind === 'backup') + ['public' => self::PublicOf($seed)];
    }

    private static function VaultPut(string $kind, string $seed, array $endorsements, ?string $drive, bool $protect): array
    {
        $a = self::Ready();
        $public = self::PublicOf($seed);
        $json = json_encode(['format' => self::VAULT_FORMAT, 'seed' => $seed, 'public' => $public,
            'endorsements' => array_values(array_filter(array_map('trim', $endorsements), fn($l) => $l !== '' && self::CheckEndorsement($l, $public) !== null))]);
        sodium_memzero($seed);
        try
        {
            return $a->VaultSave(self::VAULT_ITEMS[$kind], $json, ['label' => ($kind === 'main' ? 'Main signing key ' : 'Backup signing key ') . $public, 'protect' => $protect]
                + ($drive ? ['drive' => $drive] : []));
        }
        catch (\Throwable $e)
        {
            throw new \RuntimeException(self::Why($e));
        }
        finally
        {
            sodium_memzero($json);
        }
    }

    /** {seed, public, endorsements} from the vault, checked. */
    private static function VaultGet(string $kind, ?string $drive): array
    {
        $a = self::Ready();
        try
        {
            $r = $a->VaultLoad(self::VAULT_ITEMS[$kind], $drive ?: null);
        }
        catch (\Throwable $e)
        {
            throw new \RuntimeException(self::Why($e));
        }
        $d = json_decode((string)$r['data'], true);
        sodium_memzero($r['data']);
        if (!is_array($d) || ($d['format'] ?? '') !== self::VAULT_FORMAT || !is_string($d['seed'] ?? null))
            throw new \RuntimeException('The key in the vault is damaged.');
        $public = self::PublicOf($d['seed']);
        if ($public !== ($d['public'] ?? ''))
            throw new \RuntimeException('The key inside isn\'t the one the vault names: it\'s damaged.');
        return ['seed' => $d['seed'], 'public' => $public, 'endorsements' => array_values(array_filter((array)($d['endorsements'] ?? []), 'is_string'))];
    }

    private static function Ready(): object
    {
        $s = self::VaultState();
        if (!$s['running'] || $s['status'] !== 'allowed')
            throw new \RuntimeException($s['message']);
        return self::Agent();
    }

    private static function Why(\Throwable $e): string
    {
        return match (property_exists($e, 'type') ? $e->type : '') {
            'rejected' => 'You said no in xe-agent: nothing was done.',
            'not_confirmed' => 'Nobody opened the vault in xe-agent in time: nothing was done.',
            'not_found' => 'No vault plugged in holds that key. Plug in the drive it\'s on.',
            default => $e->getMessage(),
        };
    }

    // endregion

    // region GitHub

    /**
     * The main key as the repository secret PHPXE_SIGNING_KEY (`gh secret set`, the key on its stdin, never in an
     * argument), and its endorsements as the variable PHPXE_SIGNING_ENDORSEMENTS when there are any.
     */
    public static function ToGitHub(string $repo): array
    {
        if (!GitHub::ValidRepo($repo))
            throw new \RuntimeException('That isn\'t a GitHub repository.');
        $main = self::Main();
        if ($main['public'] === null)
            throw new \RuntimeException('There\'s no main key: make one first.');
        $r = self::Gh(['gh', 'secret', 'set', self::SECRET, '--repo', $repo], trim((string)file_get_contents($main['file'])));
        if ($r['code'] !== 0)
            throw new \RuntimeException('gh secret set: ' . self::Short($r['out']));
        $variable = false;
        if ($main['endorsements'])
        {
            $r = self::Gh(['gh', 'variable', 'set', self::VARIABLE, '--repo', $repo, '--body', implode("\n", $main['endorsements'])], null);
            if ($r['code'] !== 0)
                throw new \RuntimeException('The secret is set, but gh variable set said: ' . self::Short($r['out']));
            $variable = true;
        }
        GitHub::Forget($repo);
        return ['secret' => true, 'variable' => $variable];
    }

    private static function Gh(array $argv, ?string $stdin): array
    {
        if (self::$gh)
            return (self::$gh)($argv, $stdin);
        if (!GitHub::SignedIn())
            return ['code' => 1, 'out' => 'gh isn\'t signed in: run gh auth login (or copy the key and add the secret on GitHub yourself).'];
        return Proc::Run($argv, null, 60, ['GH_PROMPT_DISABLED' => '1'], $stdin);
    }

    private static function Short(string $s): string
    {
        return mb_substr(trim($s), 0, 300);
    }

    // endregion
}
