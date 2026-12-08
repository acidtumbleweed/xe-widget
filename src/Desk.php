<?php

namespace XeWidget;

/**
 * The desktop: every widget the person placed is a window of its own on their desktop, like an OS widget. Each is
 * phpxe-desktop's `window.open` with `desktop` (no frame, below other windows, on every workspace, not in the taskbar;
 * opaque, since see-through windows draw black on desktops without a compositor),
 * labelled `w-<placement id>`, showing /w/<id>. `Sync()` makes the open windows match the placements of allowed apps
 * (opening, closing); `Fit()` gives one its size's pixels; `Move()` keeps where the person dragged it. A placement with
 * no place yet gets a free spot from `Place()`: down the right side of the screen, then the next column to the left.
 */
final class Desk
{
    /** Pixels between widgets (and between cells of a widget bigger than 1x1). */
    public const GAP = 12;
    /** Room kept free at the screen's edges when placing. */
    public const MARGIN = 24;
    /** The screen when the page hasn't said yet. */
    public const DEFAULT_SCREEN = ['x' => 0, 'y' => 0, 'width' => 1920, 'height' => 1080];
    /** How far off the screen a widget may be put (a second monitor can be left of or above the first). */
    public const REACH = 20000;

    /** Tests: fn(string $command, array $args): mixed in place of phpxe-desktop. */
    public static ?\Closure $windows = null;

    public function __construct(private Db $db, private Board $board, private bool $desktop)
    {
    }

    public static function Label(int $id): string
    {
        return "w-$id";
    }

    /** A size ("2x1") in pixels: cells of the board's cell size, with the gaps between them. */
    public function Pixels(string $size): array
    {
        [$w, $h] = array_map('intval', explode('x', $size)) + [1, 1];
        $cell = $this->board->Settings()['cell'];
        return [$w * $cell + ($w - 1) * self::GAP, $h * $cell + ($h - 1) * self::GAP];
    }

    /** The usable screen, as the page said ({x, y, width, height}; the desktop minus panels). */
    public function Screen(): array
    {
        $s = json_decode((string)$this->db->Setting('screen', ''), true);
        return is_array($s) && isset($s['width'], $s['height']) ? $s : self::DEFAULT_SCREEN;
    }

    public function SetScreen(array $in): void
    {
        $s = [];
        foreach (['x', 'y', 'width', 'height'] as $k)
        {
            if (!is_numeric($in[$k] ?? null))
                throw new \InvalidArgumentException('The screen is {x, y, width, height}.');
            $s[$k] = (int)$in[$k];
        }
        if ($s['width'] < 320 || $s['height'] < 240 || $s['width'] > 32000 || $s['height'] > 32000 || abs($s['x']) > self::REACH || abs($s['y']) > self::REACH)
            throw new \InvalidArgumentException('That isn\'t a screen.');
        $this->db->SetSetting('screen', json_encode($s));
    }

    /** Keeps where the person put a widget (its window's top left corner). */
    public function Move(int $id, int $x, int $y): void
    {
        $this->board->Placement($id);
        if (abs($x) > self::REACH || abs($y) > self::REACH)
            throw new \InvalidArgumentException('That\'s too far off the screen.');
        $this->db->Exec('UPDATE placements SET x = ?, y = ? WHERE id = ?', [$x, $y, $id]);
    }

    /** Puts a widget back at a free spot (one lost off the screen) and moves its window there. */
    public function Replace(int $id): void
    {
        $this->board->Placement($id);
        $this->db->Exec('UPDATE placements SET x = NULL, y = NULL WHERE id = ?', [$id]);
        $this->Place();
        $at = $this->db->One('SELECT x, y FROM placements WHERE id = ?', [$id]);
        try
        {
            if (self::$windows !== null || $this->desktop)
                $this->Call('window.move', ['label' => self::Label($id), 'x' => (int)$at['x'], 'y' => (int)$at['y']]);
        }
        catch (\Throwable)
        {
        }
    }

    /** Gives every placement without a place a free one. */
    public function Place(): void
    {
        $this->db->Write(function (Db $db) {
            $rows = $db->All('SELECT id, size, x, y FROM placements ORDER BY pos, id');
            $taken = [];
            foreach ($rows as $r)
                if ($r['x'] !== null)
                    $taken[] = [(int)$r['x'], (int)$r['y'], ...$this->Pixels($r['size'])];
            foreach ($rows as $r)
            {
                if ($r['x'] !== null)
                    continue;
                [$w, $h] = $this->Pixels($r['size']);
                [$x, $y] = $this->FreeSpot($w, $h, $taken);
                $db->Exec('UPDATE placements SET x = ?, y = ? WHERE id = ?', [$x, $y, (int)$r['id']]);
                $taken[] = [$x, $y, $w, $h];
            }
        });
    }

    /** The first spot a w x h widget fits without touching another: top to bottom, right to left. */
    public function FreeSpot(int $w, int $h, array $taken): array
    {
        $s = $this->Screen();
        $step = max(20, intdiv($this->board->Settings()['cell'], 2));
        $right = $s['x'] + $s['width'] - self::MARGIN - $w;
        $top = $s['y'] + self::MARGIN;
        $bottom = $s['y'] + $s['height'] - self::MARGIN - $h;
        for ($x = $right; $x >= $s['x'] + self::MARGIN; $x -= $step)
            for ($y = $top; $y <= $bottom; $y += $step)
                if (!self::Hits([$x, $y, $w, $h], $taken))
                    return [$x, $y];
        return [$right, $top];
    }

    private static function Hits(array $r, array $taken): bool
    {
        foreach ($taken as $t)
            if ($r[0] < $t[0] + $t[2] + self::GAP && $t[0] < $r[0] + $r[2] + self::GAP && $r[1] < $t[1] + $t[3] + self::GAP && $t[1] < $r[1] + $r[3] + self::GAP)
                return true;
        return false;
    }

    /**
     * Makes the desktop match the placements: a window for each widget of an allowed app, none for anything else.
     * Never throws: outside phpxe-desktop (or with its window gone) there's nothing to do.
     */
    public function Sync(): void
    {
        try
        {
            if (self::$windows === null && !$this->desktop)
                return;
            $this->Place();
            $open = [];
            foreach ((array)$this->Call('window.list') as $w)
                if (preg_match('~^w-(\d+)$~', (string)($w['label'] ?? ''), $m))
                    $open[(int)$m[1]] = true;
            $wanted = [];
            foreach ($this->board->View() as $p)
                $wanted[$p['id']] = $p;
            foreach ($wanted as $id => $p)
            {
                if (isset($open[$id]))
                    continue;
                $at = $this->db->One('SELECT x, y FROM placements WHERE id = ?', [$id]);
                [$w, $h] = $this->Pixels($p['size']);
                try
                {
                    $this->Call('window.open', ['url' => "/w/$id", 'label' => self::Label($id), 'title' => "{$p['widget']['label']} · xe-widget",
                        'desktop' => true, 'transparent' => false, 'width' => $w, 'height' => $h, 'x' => (int)$at['x'], 'y' => (int)$at['y']]);
                }
                catch (\Throwable)
                {
                    // Opened by another request at the same moment (labels are unique): it's there.
                }
            }
            foreach (array_keys($open) as $id)
                if (!isset($wanted[$id]))
                    try { $this->Call('window.close', ['label' => self::Label($id)]); } catch (\Throwable) { }
        }
        catch (\Throwable)
        {
        }
    }

    /** Gives a widget's window its size's pixels (after the person picked another size). */
    public function Fit(int $id): void
    {
        try
        {
            if (self::$windows === null && !$this->desktop)
                return;
            [$w, $h] = $this->Pixels($this->board->Placement($id)['size']);
            $this->Call('window.setSize', ['label' => self::Label($id), 'width' => $w, 'height' => $h]);
        }
        catch (\Throwable)
        {
        }
    }

    /** Every widget's window to its size (after the cell size changed). */
    public function FitAll(): void
    {
        foreach ($this->board->View() as $p)
            $this->Fit($p['id']);
    }

    private function Call(string $command, array $args = []): mixed
    {
        return self::$windows !== null ? (self::$windows)($command, $args) : \Phpxe\Desktop\Desktop::Call($command, $args);
    }
}
