<?php

namespace XeDeploy;

/**
 * Everything xe-deploy fetches: https:// only, redirects followed (GitHub's release downloads redirect). Tests set
 * $transport = fn(string $url): ?string to answer without a network.
 */
final class Http
{
    public static ?\Closure $transport = null;
    public const USER_AGENT = 'xe-deploy';
    /** Why the last Get() returned null: GitHub's own message when it gave one (e.g. its rate limit). */
    public static ?string $lastProblem = null;

    public static function Https(string $url): bool
    {
        return strlen($url) <= 1000 && (bool)preg_match('~^https://[a-z0-9.\-]+(:\d+)?/\S*$~i', $url);
    }

    /** A small thing (a list, a signature, an icon), at most $max bytes, or null. */
    public static function Get(string $url, int $max = 2_000_000, int $timeout = 20): ?string
    {
        self::$lastProblem = null;
        if (self::$transport)
            return (self::$transport)($url);
        if (!self::Https($url))
            return null;
        $f = @fopen($url, 'rb', false, self::Context($timeout));
        if ($f === false)
        {
            self::$lastProblem = 'No connection to ' . self::Host($url) . '.';
            return null;
        }
        if (!self::Ok($f, false))
        {
            $answer = json_decode((string)stream_get_contents($f, 4096), true);
            self::$lastProblem = is_string($answer['message'] ?? null) ? $answer['message'] : 'It answered with an error.';
            fclose($f);
            return null;
        }
        $body = stream_get_contents($f, $max + 1);
        fclose($f);
        return $body === false || strlen($body) > $max ? null : $body;
    }

    /**
     * Downloads $url into $to (by a .part name, renamed when complete). $progress(int $done, int $total) is called
     * as it goes ($total 0 = unknown). Throws with the reason.
     */
    public static function Download(string $url, string $to, ?callable $progress = null, int $max = 1_500_000_000): void
    {
        $part = $to . '.part';
        @unlink($part);
        if (self::$transport)
        {
            $body = (self::$transport)($url);
            if ($body === null)
                throw new \RuntimeException('The download couldn\'t be reached.');
            file_put_contents($part, $body);
            $progress && $progress(strlen($body), strlen($body));
            rename($part, $to);
            return;
        }
        if (!self::Https($url))
            throw new \RuntimeException('Downloads only come from https:// addresses.');
        $in = @fopen($url, 'rb', false, self::Context(60));
        if ($in === false || !self::Ok($in))
            throw new \RuntimeException('The download couldn\'t be reached (' . self::Host($url) . ').');
        $total = self::Length($in);
        $out = fopen($part, 'wb');
        $done = 0;
        $last = 0.0;
        while (!feof($in))
        {
            $chunk = fread($in, 256 * 1024);
            if ($chunk === false)
                break;
            fwrite($out, $chunk);
            $done += strlen($chunk);
            if ($done > $max)
                break;
            if ($progress && microtime(true) - $last > 0.25)
            {
                $progress($done, $total);
                $last = microtime(true);
            }
        }
        $timedOut = stream_get_meta_data($in)['timed_out'] ?? false;
        fclose($in);
        fclose($out);
        if ($done > $max || $timedOut || ($total > 0 && $done !== $total))
        {
            @unlink($part);
            throw new \RuntimeException($done > $max ? 'The download is too big.' : 'The download was cut short: try again.');
        }
        $progress && $progress($done, $total ?: $done);
        rename($part, $to);
    }

    private static function Context(int $timeout)
    {
        return stream_context_create(['http' => [
            'timeout' => $timeout,
            'follow_location' => 1,
            'max_redirects' => 8,
            'header' => 'User-Agent: ' . self::USER_AGENT . "\r\n",
            'ignore_errors' => true,
        ]]);
    }

    /** Did the last response (after redirects) say 200? */
    private static function Ok($stream, bool $close = true): bool
    {
        $status = 0;
        foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $h)
            if (is_string($h) && preg_match('~^HTTP/\S+ (\d{3})~', $h, $m))
                $status = (int)$m[1];
        if ($status !== 200 && $close)
            fclose($stream);
        return $status === 200;
    }

    private static function Length($stream): int
    {
        $len = 0;
        foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $h)
            if (is_string($h) && preg_match('~^HTTP/~', $h))
                $len = 0; // a new response (a redirect's target)
            elseif (is_string($h) && preg_match('~^Content-Length:\s*(\d+)~i', $h, $m))
                $len = (int)$m[1];
        return $len;
    }

    public static function Host(string $url): string
    {
        return (string)(parse_url($url, PHP_URL_HOST) ?: $url);
    }
}
