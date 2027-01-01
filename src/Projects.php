<?php

namespace XeDeploy;

/**
 * The projects xe-deploy looks after: every app in xe-developer (read from its own list, never changed) plus folders
 * added here. Hiding one of xe-developer's only hides it here. Every API call names a project by its path, and
 * only paths on this list are accepted.
 */
final class Projects
{
    public const MAX = 200;

    /** $xeDeveloperDb = xe-developer's SQLite file (its `projects` table), null = don't read it. */
    public function __construct(private Settings $settings, private ?string $xeDeveloperDb)
    {
    }

    /**
     * xe-developer's database beside our data folder: ~/.local/share/<its id>/xe-developer.sqlite, on Windows
     * %APPDATA%\<its id>\xe-developer.sqlite.
     */
    public static function XeDeveloperDb(string $ourDataDir): string
    {
        $s = DIRECTORY_SEPARATOR;
        return dirname(rtrim($ourDataDir, '/\\')) . "{$s}com.acidtumbleweed.xedeveloper{$s}xe-developer.sqlite";
    }

    /** @return list<array{path: string, name: string, from: string, exists: bool, git: bool}> sorted by name */
    public function List(): array
    {
        $hidden = $this->settings->Get('hidden', []);
        $seen = [];
        $out = [];
        foreach ([[$this->FromXeDeveloper(), 'xe-developer'], [$this->settings->Get('projects', []), 'xe-deploy']] as [$paths, $from])
            foreach ($paths as $path)
            {
                $path = rtrim((string)$path, '/\\');
                if ($path === '' || isset($seen[$path]) || in_array($path, $hidden, true) && $from === 'xe-developer')
                    continue;
                $seen[$path] = true;
                $out[] = ['path' => $path, 'name' => self::NameOf($path), 'from' => $from, 'exists' => is_dir($path), 'git' => is_dir("$path/.git")];
            }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return array_slice($out, 0, self::MAX);
    }

    /** Whether $path is one of the list's (the only paths the API acts on). */
    public function Known(string $path): bool
    {
        $path = rtrim($path, '/\\');
        foreach ($this->List() as $p)
            if ($p['path'] === $path)
                return true;
        return false;
    }

    /** Adds a git repository's top folder. Returns it. */
    public function Add(string $path): array
    {
        $real = realpath(self::Plain(trim($path)));
        if ($real === false || !is_dir($real))
            throw new \InvalidArgumentException("There's no folder at $path.");
        if (!is_dir("$real/.git") || !Git::IsRepo($real))
            throw new \InvalidArgumentException("$real isn't the top folder of a git repository.");
        $hidden = array_values(array_diff($this->settings->Get('hidden', []), [$real]));
        $this->settings->Set('hidden', $hidden ?: null);
        $mine = $this->settings->Get('projects', []);
        if (!in_array($real, $mine, true))
        {
            if (count($mine) >= self::MAX)
                throw new \InvalidArgumentException('That\'s as many projects as xe-deploy keeps.');
            $mine[] = $real;
            $this->settings->Set('projects', $mine);
        }
        return ['path' => $real, 'name' => self::NameOf($real)];
    }

    /**
     * A Windows path without the "verbatim" prefix a canonical path carries there (\\?\C:\dev\app: what
     * phpxe-desktop launchers before 0.5.36 put in `xe-deploy <folder>`'s open URL; PHP's realpath doesn't take it).
     */
    public static function Plain(string $path): string
    {
        if (str_starts_with($path, '\\\\?\\UNC\\'))
            return '\\\\' . substr($path, 8);
        return str_starts_with($path, '\\\\?\\') ? substr($path, 4) : $path;
    }

    /** Takes $path off the list (one of xe-developer's is hidden here: xe-developer keeps it). */
    public function Remove(string $path): void
    {
        $path = rtrim($path, '/');
        $mine = $this->settings->Get('projects', []);
        $this->settings->Set('projects', array_values(array_diff($mine, [$path])) ?: null);
        if (in_array($path, $this->FromXeDeveloper(), true))
        {
            $hidden = $this->settings->Get('hidden', []);
            $hidden[] = $path;
            $this->settings->Set('hidden', array_values(array_unique($hidden)));
        }
    }

    /** A project's name: its phpxe-desktop.json name, else its package name, else its folder. */
    public static function NameOf(string $path): string
    {
        foreach (['phpxe-desktop.json' => 'name', 'package.json' => 'name', 'composer.json' => 'name'] as $file => $key)
        {
            $data = is_file("$path/$file") ? json_decode((string)@file_get_contents("$path/$file"), true) : null;
            if (is_array($data) && is_string($data[$key] ?? null) && $data[$key] !== '')
                return $file === 'composer.json' ? basename($data[$key]) : $data[$key];
        }
        return basename($path);
    }

    /** xe-developer's projects (its paths), [] when it isn't installed or can't be read. */
    private function FromXeDeveloper(): array
    {
        // SQLite3, not PDO: the static PHP with sodium (static-php.dev's bulk set) has no pdo_sqlite.
        if ($this->xeDeveloperDb === null || !is_file($this->xeDeveloperDb) || !class_exists(\SQLite3::class))
            return [];
        try
        {
            $db = new \SQLite3($this->xeDeveloperDb, SQLITE3_OPEN_READONLY);
            $db->enableExceptions(true);
            $db->busyTimeout(2000);
            $db->exec('PRAGMA query_only = 1');
            $rows = $db->query('SELECT path FROM projects ORDER BY path');
            $paths = [];
            while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false)
                $paths[] = (string) $row[0];
            $db->close();
            return $paths;
        }
        catch (\Exception)
        {
            return [];
        }
    }
}
