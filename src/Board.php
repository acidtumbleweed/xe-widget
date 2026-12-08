<?php

namespace XeWidget;

/**
 * The board: the widgets the person put on it, in their order and at their sizes, on a grid of `columns` x square
 * cells of `cell` pixels. Only the person places, moves, resizes and removes widgets (the window's /api); apps only
 * offer them and send what they show. The grid packs them in order (no gaps, no overlaps), so a placement is just a
 * position in the list and a size from the widget's own `sizes`.
 */
final class Board
{
    public const MAX_ON_BOARD = 40;
    public const COLUMNS = [2, 8];
    public const DEFAULT_COLUMNS = 4;
    public const CELL = [100, 320];
    public const DEFAULT_CELL = 170;

    /**
     * The policy every html widget's frame runs under (with sandbox="allow-scripts", no same-origin): its own inline
     * script and styles, pictures and fonts sent inside it, nothing from the network, no forms, no pop-ups, no frames.
     */
    public const FRAME_POLICY = "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; font-src data:; media-src data:; form-action 'none'";

    public function __construct(private Db $db)
    {
    }

    /** columns, cell (px). */
    public function Settings(): array
    {
        return [
            'columns' => self::Clamp((int)$this->db->Setting('columns', self::DEFAULT_COLUMNS), self::COLUMNS),
            'cell' => self::Clamp((int)$this->db->Setting('cell', self::DEFAULT_CELL), self::CELL),
        ];
    }

    public function SetSettings(array $in): void
    {
        if (isset($in['columns']))
        {
            $c = (int)$in['columns'];
            if ($c < self::COLUMNS[0] || $c > self::COLUMNS[1])
                throw new \InvalidArgumentException('The board is ' . self::COLUMNS[0] . ' to ' . self::COLUMNS[1] . ' columns wide.');
            $this->db->SetSetting('columns', $c);
        }
        if (isset($in['cell']))
        {
            $c = (int)$in['cell'];
            if ($c < self::CELL[0] || $c > self::CELL[1])
                throw new \InvalidArgumentException('A cell is ' . self::CELL[0] . ' to ' . self::CELL[1] . ' pixels.');
            $this->db->SetSetting('cell', $c);
        }
    }

    /** Puts a widget on the board (at the end, at $size or its first size). @return int the placement's id */
    public function Add(int $widgetId, ?string $size = null): int
    {
        return $this->db->Write(function (Db $db) use ($widgetId, $size) {
            $w = $db->One('SELECT w.*, a.status FROM widgets w JOIN apps a ON a.id = w.app_id WHERE w.id = ?', [$widgetId])
                ?? throw new \InvalidArgumentException('There\'s no such widget.');
            if ($w['status'] !== 'allowed')
                throw new \InvalidArgumentException('Allow its app first (under Apps).');
            if ($db->Value('SELECT id FROM placements WHERE widget_id = ?', [$widgetId]) !== null)
                throw new \InvalidArgumentException('It\'s on the board already.');
            if ((int)$db->Value('SELECT COUNT(*) FROM placements') >= self::MAX_ON_BOARD)
                throw new \InvalidArgumentException('The board holds up to ' . self::MAX_ON_BOARD . ' widgets: take one off first.');
            $sizes = json_decode($w['sizes'], true) ?: ['1x1'];
            $size ??= $sizes[0];
            if (!in_array($size, $sizes, true))
                throw new \InvalidArgumentException('That widget comes in ' . implode(', ', $sizes) . '.');
            $pos = (int)$db->Value('SELECT COALESCE(MAX(pos), 0) FROM placements') + 1;
            return $db->Exec('INSERT INTO placements (widget_id, pos, size, created_at) VALUES (?, ?, ?, ?)', [$widgetId, $pos, $size, Clock::Stamp()]);
        });
    }

    public function Remove(int $id): void
    {
        $this->db->Exec('DELETE FROM placements WHERE id = ?', [$id]);
    }

    public function Resize(int $id, string $size): void
    {
        $p = $this->Placement($id);
        if (!in_array($size, $p['sizes'], true))
            throw new \InvalidArgumentException('That widget comes in ' . implode(', ', $p['sizes']) . '.');
        $this->db->Exec('UPDATE placements SET size = ? WHERE id = ?', [$size, $id]);
    }

    /** The whole order at once: $ids = every placement's id, first to last (what a drag in the window ends with). */
    public function Order(array $ids): void
    {
        $this->db->Write(function (Db $db) use ($ids) {
            $have = array_map('intval', array_column($db->All('SELECT id FROM placements'), 'id'));
            $ids = array_map('intval', $ids);
            sort($have);
            $sorted = $ids;
            sort($sorted);
            if ($sorted !== $have)
                throw new \InvalidArgumentException('The order must list every widget on the board once.');
            foreach ($ids as $i => $id)
                $db->Exec('UPDATE placements SET pos = ? WHERE id = ?', [$i + 1, $id]);
        });
    }

    /** Slides: seconds per slide (null = what the app suggests), and whether they're held still. */
    public function SetSlides(int $id, ?int $interval, ?bool $paused): void
    {
        $this->Placement($id);
        if ($interval !== null && ($interval < Widgets::MIN_INTERVAL || $interval > Widgets::MAX_INTERVAL))
            throw new \InvalidArgumentException('Slides turn every ' . Widgets::MIN_INTERVAL . ' to ' . Widgets::MAX_INTERVAL . ' seconds.');
        $this->db->Exec('UPDATE placements SET interval = ? WHERE id = ?', [$interval, $id]);
        if ($paused !== null)
            $this->db->Exec('UPDATE placements SET paused = ? WHERE id = ?', [$paused ? 1 : 0, $id]);
    }

    /** A placement with its widget's sizes and app. */
    public function Placement(int $id): array
    {
        $p = $this->db->One('SELECT p.*, w.sizes, w.app_id, a.slug AS app_slug, a.name AS app_name, a.status AS app_status FROM placements p JOIN widgets w ON w.id = p.widget_id JOIN apps a ON a.id = w.app_id WHERE p.id = ?', [$id])
            ?? throw new \InvalidArgumentException('That widget isn\'t on the board.');
        $p['sizes'] = json_decode($p['sizes'], true) ?: ['1x1'];
        return $p;
    }

    /**
     * What the window draws: every placement of an allowed app in order, with its widget and content. Widgets of apps
     * that are waiting or blocked stay placed but aren't shown (allowing the app again brings them back).
     */
    public function View(): array
    {
        $rows = $this->db->All(
            "SELECT p.id AS pid, p.pos, p.size, p.interval, p.paused, w.*, a.name AS app_name, a.slug AS app_slug, a.status AS app_status
             FROM placements p JOIN widgets w ON w.id = p.widget_id JOIN apps a ON a.id = w.app_id
             WHERE a.status = 'allowed' ORDER BY p.pos, p.id");
        $out = [];
        foreach ($rows as $r)
        {
            $content = $r['content'] !== null ? json_decode($r['content'], true) : null;
            $out[] = [
                'id' => (int)$r['pid'],
                'size' => $r['size'],
                'interval' => $r['interval'] !== null ? (int)$r['interval'] : null,
                'paused' => (bool)$r['paused'],
                'widget' => Widgets::View($r),
                'content' => $content,
            ];
        }
        return $out;
    }

    /** Widgets of allowed apps that aren't on the board (the "Add a widget" list). */
    public function Available(): array
    {
        return array_map(fn($r) => Widgets::View($r), $this->db->All(
            "SELECT w.*, a.name AS app_name, a.slug AS app_slug, a.status AS app_status FROM widgets w JOIN apps a ON a.id = w.app_id
             WHERE a.status = 'allowed' AND w.id NOT IN (SELECT widget_id FROM placements) ORDER BY a.name COLLATE NOCASE, w.label COLLATE NOCASE"));
    }

    public function Count(): int
    {
        return (int)$this->db->Value("SELECT COUNT(*) FROM placements p JOIN widgets w ON w.id = p.widget_id JOIN apps a ON a.id = w.app_id WHERE a.status = 'allowed'");
    }

    private static function Clamp(int $v, array $range): int
    {
        return max($range[0], min($range[1], $v));
    }
}
