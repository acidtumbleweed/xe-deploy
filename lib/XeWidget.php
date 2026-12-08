<?php

namespace XeWidget\Client;

use Phpxe\Desktop\DesktopException;
use Phpxe\Desktop\LocalApi;

/**
 * xe-widget's client for PHP apps: copy this file into your app (it needs only acidtumbleweed/phpxe-desktop, which
 * every phpxe-desktop app has).
 *
 *     $board = XeWidget::Connect('com.example.clocks', 'Clocks', [
 *         ['name' => 'home', 'label' => 'Clock: home', 'kind' => 'html', 'sizes' => ['1x1', '2x1']],
 *         ['name' => 'tips', 'label' => 'Tips', 'kind' => 'slides', 'sizes' => ['2x1', '2x2']],
 *     ], Desktop::DataDir() . '/xe-widget.key');
 *     if ($board !== null) {          // null = xe-widget isn't running: nothing to do
 *         $board->Html('home', '<div class="t">…</div><script>…</script>', '.t { font-size: 40px }');
 *         $board->Slides('tips', [['title' => 'Did you know?', 'text' => '…', 'image' => 'cache/tip1.jpg']]);
 *     }
 *
 * Kinds: `html` = your own drawing (any HTML, CSS and inline script, with pictures and fonts inside it as data: URLs:
 * the board shows it in a sandboxed frame with no network). Clicking an element marked data-open (or calling
 * xeWidget.open() from its script) opens your app. `slides` = a list of {title, text, image, open} that xe-widget draws
 * and turns over; the person picks how fast. `sizes` = which of 1x1 2x1 1x2 2x2 3x1 3x2 4x1 4x2 4x3 (columns x rows)
 * the person may choose; the first is where it starts.
 *
 * A widget can also be read from your app instead of sent: give it `source` (a path under your manifest's localApi,
 * such as /v1/widgets/clock, answering the same JSON as Html()/Slides() send) and `refresh` (seconds, 30 or more);
 * xe-widget reads it while the widget is on the board and your app is running.
 *
 * Errors come as XeWidgetError with the `type` programs act on: blocked (the person blocked your app), not_found (a
 * widget you didn't declare), bad_request, too_large, too_often (at most one change every 2 seconds per widget),
 * unavailable. A pending app (not allowed yet) may send content: it shows once the person allows it.
 */
final class XeWidget
{
    public const ID = 'com.acidtumbleweed.xewidget';

    private function __construct(private LocalApi $api, private string $key, private array $hello)
    {
    }

    /**
     * Says hello (every start: it keeps the widgets current) and returns the connection, or null when xe-widget isn't
     * running. The key xe-widget gives the app is kept in $keyFile (0600).
     */
    public static function Connect(string $app, string $name, array $widgets, string $keyFile, string $description = ''): ?self
    {
        $api = LocalApi::Find(self::ID);
        if ($api === null)
            return null;
        $key = is_file($keyFile) ? trim((string)file_get_contents($keyFile)) : '';
        $hello = self::Call($api, 'POST', '/v1/hello', ['app' => $app, 'name' => $name, 'description' => $description, 'widgets' => $widgets], $key);
        if (isset($hello['key']))
        {
            $key = $hello['key'];
            @mkdir(dirname($keyFile), 0700, true);
            file_put_contents($keyFile, $key);
            @chmod($keyFile, 0600);
        }
        return new self($api, $key, $hello);
    }

    /** allowed | pending | blocked, as of the hello. */
    public function Status(): string
    {
        return (string)$this->hello['status'];
    }

    /** Now: status, and each widget's {name, kind, placed, size, updated}, plus the limits. */
    public function Check(): array
    {
        return self::Call($this->api, 'GET', '/v1/status', null, $this->key);
    }

    /** The names of your widgets that are on the board (worth keeping up to date) => their size. */
    public function Placed(): array
    {
        $out = [];
        foreach ($this->Check()['widgets'] ?? [] as $w)
            if ($w['placed'])
                $out[$w['name']] = $w['size'];
        return $out;
    }

    /** Sends an html widget's drawing. */
    public function Html(string $widget, string $html, string $css = ''): array
    {
        return $this->Send($widget, ['html' => $html, 'css' => $css]);
    }

    /**
     * Sends a slides widget's slides: [{title, text, image, open}] (image = a file path, a data: URL or ''; open =
     * clicking it opens your app, default true). $interval = the seconds you suggest per slide (the person decides).
     */
    public function Slides(string $widget, array $slides, int $interval = 8): array
    {
        foreach ($slides as &$s)
            if (($s['image'] ?? '') !== '' && !str_starts_with($s['image'], 'data:'))
                $s['image'] = self::DataUrl($s['image']);
        return $this->Send($widget, ['slides' => $slides, 'interval' => $interval]);
    }

    /** Sends any content as it is (what Html()/Slides() build). */
    public function Send(string $widget, array $content): array
    {
        return self::Call($this->api, 'POST', '/v1/widgets/' . rawurlencode($widget), $content, $this->key)['widget'] ?? [];
    }

    /** A picture file as a data: URL (PNG, JPEG, GIF or WebP; keep it small: up to 192 KB). */
    public static function DataUrl(string $file): string
    {
        $type = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
            default => throw new XeWidgetError('bad_request', 'Pictures are JPEG, PNG, GIF or WebP.'),
        };
        $data = @file_get_contents($file);
        if ($data === false)
            throw new XeWidgetError('bad_request', "Can't read $file.");
        return "data:$type;base64," . base64_encode($data);
    }

    private static function Call(LocalApi $api, string $method, string $path, ?array $body, string $key): array
    {
        try
        {
            $r = $api->Request($method, $path, $body, 20, $key !== '' ? ["X-Xe-Widget-Key: $key"] : []);
        }
        catch (DesktopException $e)
        {
            $err = is_array($e->answer) ? ($e->answer['error'] ?? null) : null;
            if (is_array($err))
                throw new XeWidgetError((string)($err['type'] ?? 'unavailable'), (string)($err['message'] ?? 'xe-widget refused it.'));
            throw new XeWidgetError('unavailable', 'xe-widget didn\'t answer (is it still running?): ' . $e->getMessage());
        }
        if (!is_array($r))
            throw new XeWidgetError('unavailable', 'xe-widget sent back something that isn\'t JSON.');
        if (isset($r['error']) && is_array($r['error']))
            throw new XeWidgetError((string)($r['error']['type'] ?? 'unavailable'), (string)($r['error']['message'] ?? 'xe-widget refused it.'));
        return $r;
    }
}

/** An answer from xe-widget that isn't a success; `type` is what programs act on (see XeWidget). */
final class XeWidgetError extends \RuntimeException
{
    public function __construct(public readonly string $type, string $message)
    {
        parent::__construct($message);
    }
}
