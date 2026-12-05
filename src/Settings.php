<?php

namespace XeDeploy;

/** The app's settings: one JSON file in its data folder (projects added here, hidden ones, notes added to releases). */
final class Settings
{
    public function __construct(private string $file)
    {
    }

    public function Get(string $key, mixed $default = null): mixed
    {
        return $this->All()[$key] ?? $default;
    }

    /** Sets a value (null removes it). */
    public function Set(string $key, mixed $value): void
    {
        @mkdir(dirname($this->file), 0775, true);
        $f = fopen($this->file, 'c+');
        flock($f, LOCK_EX);
        $data = json_decode((string)stream_get_contents($f), true);
        $data = is_array($data) ? $data : [];
        if ($value === null)
            unset($data[$key]);
        else
            $data[$key] = $value;
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        fflush($f);
        flock($f, LOCK_UN);
        fclose($f);
    }

    /** One entry of a map setting (e.g. a key per app id). */
    public function GetIn(string $key, string $sub, mixed $default = null): mixed
    {
        $map = $this->Get($key, []);
        return is_array($map) && array_key_exists($sub, $map) ? $map[$sub] : $default;
    }

    public function SetIn(string $key, string $sub, mixed $value): void
    {
        $map = $this->Get($key, []);
        $map = is_array($map) ? $map : [];
        if ($value === null)
            unset($map[$sub]);
        else
            $map[$sub] = $value;
        $this->Set($key, $map ?: null);
    }

    private function All(): array
    {
        $data = json_decode((string)@file_get_contents($this->file), true);
        return is_array($data) ? $data : [];
    }
}
