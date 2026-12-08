<?php

namespace XeDeploy;

/**
 * xe-deploy's widget on xe-widget's board (when xe-widget runs): "To push" = the projects with commits that aren't on
 * their remote yet, a branch with no upstream, or uncommitted changes. Sent whenever the project list is drawn, and
 * only when it changed; a click on it opens xe-deploy. The client is xe-widget's own (lib/XeWidget.php, copied).
 */
final class Widget
{
    public const DECLARED = [['name' => 'unpushed', 'label' => 'To push', 'kind' => 'html', 'sizes' => ['2x2', '2x1', '3x2', '1x1'],
        'description' => 'Projects with commits or changes that aren\'t pushed yet.']];

    /** What needs pushing, from /api/projects rows (those with git facts), the most first. */
    public static function Waiting(array $rows): array
    {
        $out = [];
        foreach ($rows as $p)
        {
            if (!isset($p['ahead']))
                continue;
            $why = [];
            if ($p['ahead'] > 0)
                $why[] = $p['ahead'] === 1 ? '1 commit' : "{$p['ahead']} commits";
            if (($p['branch'] ?? null) !== null && ($p['lastCommit'] ?? null) !== null && !($p['upstream'] ?? true))
                $why[] = 'not on the remote yet';
            if ($p['changed'] > 0)
                $why[] = $p['changed'] === 1 ? '1 changed file' : "{$p['changed']} changed files";
            if ($why)
                $out[] = ['name' => (string)($p['name'] ?? basename($p['path'])), 'branch' => (string)($p['branch'] ?? ''), 'why' => implode(' + ', $why),
                    'weight' => $p['ahead'] * 1000 + $p['changed']];
        }
        usort($out, fn($a, $b) => $b['weight'] <=> $a['weight'] ?: strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** The widget's drawing: {html, css}. Everything from projects is escaped. */
    public static function Content(array $waiting): array
    {
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $n = count($waiting);
        if ($n === 0)
            $html = '<div class="all" data-open><div class="mark">✓</div><div>Everything is pushed</div></div>';
        else
        {
            $html = '<div class="list" data-open><h2>' . ($n === 1 ? '1 project to push' : "$n projects to push") . '</h2><ul>';
            foreach (array_slice($waiting, 0, 12) as $w)
                $html .= '<li><b>' . $h($w['name']) . '</b><span>' . $h(trim($w['branch'] . ' · ' . $w['why'], ' ·')) . '</span></li>';
            if ($n > 12)
                $html .= '<li class="more">and ' . ($n - 12) . ' more</li>';
            $html .= '</ul></div>';
        }
        $css = 'body{padding:12px 14px;box-sizing:border-box}.list{height:100%;overflow:auto;scrollbar-width:thin}'
            . 'h2{margin:0 0 6px;font-size:11.5px;text-transform:uppercase;letter-spacing:.08em;color:var(--xw-muted)}'
            . 'ul{list-style:none;margin:0;padding:0}li{display:flex;flex-direction:column;padding:6px 0;border-top:1px solid var(--xw-line)}'
            . 'li b{color:var(--xw-accent);font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
            . 'li span{font-size:12px;color:var(--xw-muted)}li.more{font-size:12px;color:var(--xw-muted)}'
            . '.all{height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;color:var(--xw-muted)}'
            . '.mark{font-size:30px;color:var(--xw-accent)}';
        return ['html' => $html, 'css' => $css];
    }

    /**
     * Sends the widget when its content changed since the last time (remembered in $stampFile). $connect returns the
     * xe-widget client or null when it isn't running. Never throws: the widget is a bonus, the page must load.
     */
    public static function Update(array $rows, string $stampFile, \Closure $connect): bool
    {
        try
        {
            $content = self::Content(self::Waiting($rows));
            $hash = sha1(json_encode($content));
            if (@file_get_contents($stampFile) === $hash)
                return false;
            $board = $connect();
            if ($board === null)
                return false;
            $board->Send('unpushed', $content);
            @file_put_contents($stampFile, $hash);
            return true;
        }
        catch (\Throwable)
        {
            return false;
        }
    }
}
