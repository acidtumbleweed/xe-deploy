<?php

namespace XeDeploy;

/** Version numbers: MAJOR.MINOR.PATCH with an optional -pre part (1.4.0, 0.3.1, 2.0.0-beta.1). */
final class Version
{
    public const PATTERN = '(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z.-]+))?';

    public static function Valid(string $v): bool
    {
        return strlen($v) <= 40 && (bool)preg_match('/^' . self::PATTERN . '$/', $v);
    }

    /** [major, minor, patch, pre] or null. */
    public static function Parse(string $v): ?array
    {
        if (!preg_match('/^' . self::PATTERN . '$/', $v, $m))
            return null;
        return [(int)$m[1], (int)$m[2], (int)$m[3], $m[4] ?? ''];
    }

    /** <0, 0, >0 like strcmp; a pre-release comes before its release (1.0.0-rc.1 < 1.0.0). */
    public static function Compare(string $a, string $b): int
    {
        $x = self::Parse($a);
        $y = self::Parse($b);
        if ($x === null || $y === null)
            return version_compare($a, $b);
        for ($i = 0; $i < 3; $i++)
            if ($x[$i] !== $y[$i])
                return $x[$i] <=> $y[$i];
        if ($x[3] === $y[3])
            return 0;
        if ($x[3] === '' || $y[3] === '')
            return $x[3] === '' ? 1 : -1;
        return version_compare($x[3], $y[3]);
    }

    /** The next patch/minor/major after $v (a pre-release becomes its own release). */
    public static function Bump(string $v, string $part): string
    {
        $p = self::Parse($v) ?? [0, 0, 0, ''];
        if ($p[3] !== '' && $part === 'patch')
            return "$p[0].$p[1].$p[2]";
        return match ($part) {
            'major' => ($p[0] + 1) . '.0.0',
            'minor' => "$p[0]." . ($p[1] + 1) . '.0',
            default => "$p[0].$p[1]." . ($p[2] + 1),
        };
    }

    /** The three usual next versions after $v. */
    public static function Next(string $v): array
    {
        return ['patch' => self::Bump($v, 'patch'), 'minor' => self::Bump($v, 'minor'), 'major' => self::Bump($v, 'major')];
    }
}
