<?php

namespace XeWidget;

/**
 * The widgets apps offer, and what each shows. An app declares its widgets in its hello (name, label, kind, the sizes
 * it can be drawn at, and optionally a `source` on its own local API that xe-widget reads every `refresh` seconds while
 * the widget is on the board and the app is running); the app then pushes content (POST /v1/widgets/<name>) whenever it
 * has something new, or xe-widget pulls it.
 *
 * Two kinds:
 *   html    {html, css}: the app draws it as it likes. The board shows it in a sandboxed frame that can't reach the
 *           network, the app, xe-widget or the computer (Board::FramePolicy): scripts run, but only on what was sent.
 *   slides  {slides: [{title, text, image, open}], interval}: xe-widget draws them and turns them over; the person
 *           chooses how fast (the app only suggests) and may pause them.
 * The rules (sizes, how much may be sent and how often, what a widget may do) are xe-widget's, never the app's.
 */
final class Widgets
{
    public const KINDS = ['html', 'slides'];
    /** Every size a widget may be drawn at: columns x rows of the board's grid. */
    public const SIZES = ['1x1', '2x1', '1x2', '2x2', '3x1', '3x2', '4x1', '4x2', '4x3'];
    public const MAX_PER_APP = 20;
    /** The most one widget's content may weigh (as JSON). */
    public const MAX_CONTENT = 262_144;
    public const MAX_CSS = 65_536;
    public const MAX_SLIDES = 20;
    /** The most a slide's picture may weigh (a data: URL). */
    public const MAX_IMAGE = 196_608;
    /** An app may send a widget's content at most this often (seconds). */
    public const MIN_PUSH = 2;
    /** Pulled widgets: the shortest refresh allowed (seconds), and the longest. */
    public const MIN_REFRESH = 30;
    public const MAX_REFRESH = 86_400;
    /** Slides: how fast they may turn (seconds). */
    public const MIN_INTERVAL = 3;
    public const MAX_INTERVAL = 300;
    public const DEFAULT_INTERVAL = 8;

    /** Tests replace this: fn(string $app, string $path): mixed (the app's answer, or null when it isn't running). */
    public static ?\Closure $fetch = null;

    public function __construct(private Db $db)
    {
    }

    /** One widget from a hello, checked: [name, label, description, kind, sizes, source, refresh]. */
    public static function Declaration(mixed $w): array
    {
        if (!is_array($w))
            throw new ApiError('bad_request', 'Each widget is an object: {name, label, kind, sizes}.', 422);
        $name = (string)($w['name'] ?? '');
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/', $name))
            throw new ApiError('bad_request', 'A widget\'s "name" is up to 40 letters, digits, - and _ (such as "clock").', 422);
        $kind = (string)($w['kind'] ?? 'html');
        if (!in_array($kind, self::KINDS, true))
            throw new ApiError('bad_request', "Widget \"$name\": \"kind\" is html or slides.", 422);
        $sizes = $w['sizes'] ?? ['1x1'];
        if (!is_array($sizes) || $sizes === [] || array_diff($sizes, self::SIZES))
            throw new ApiError('bad_request', "Widget \"$name\": \"sizes\" is a list of " . implode(', ', self::SIZES) . ' (the first is the one it starts at).', 422);
        $source = (string)($w['source'] ?? '');
        $refresh = (int)($w['refresh'] ?? 0);
        if ($source !== '')
        {
            if (!preg_match('~^/[A-Za-z0-9/_.-]{0,199}$~', $source) || str_contains($source, '..') || str_contains($source, '//'))
                throw new ApiError('bad_request', "Widget \"$name\": \"source\" is a path on your app's local API, such as /v1/widgets/clock.", 422);
            if ($refresh < self::MIN_REFRESH || $refresh > self::MAX_REFRESH)
                throw new ApiError('bad_request', "Widget \"$name\": with a source, \"refresh\" is how often xe-widget reads it, " . self::MIN_REFRESH . ' to ' . self::MAX_REFRESH . ' seconds.', 422);
        }
        else
            $refresh = 0;
        return [
            'name' => $name,
            'label' => trim(mb_substr((string)($w['label'] ?? ''), 0, 60)) ?: $name,
            'description' => trim(mb_substr((string)($w['description'] ?? ''), 0, 200)),
            'kind' => $kind,
            'sizes' => array_values(array_unique($sizes)),
            'source' => $source,
            'refresh' => $refresh,
        ];
    }

    /**
     * Keeps an app's widgets as its hello lists them (inside the hello's transaction): gone ones leave the board.
     * $removeOthers false (a scan of an app that has run) only adds and updates: what the running app says wins.
     */
    public function Declare(int $appId, array $list, bool $removeOthers = true): void
    {
        $names = [];
        foreach ($list as $d)
        {
            $names[] = $d['name'];
            $row = $this->db->One('SELECT id, kind FROM widgets WHERE app_id = ? AND name = ?', [$appId, $d['name']]);
            if ($row === null)
                $this->db->Exec('INSERT INTO widgets (app_id, name, label, description, kind, sizes, source, refresh, created_at, seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$appId, $d['name'], $d['label'], $d['description'], $d['kind'], json_encode($d['sizes']), $d['source'], $d['refresh'], Clock::Stamp(), Clock::Stamp()]);
            else
            {
                // A widget that changes kind starts empty: old content is the wrong shape.
                $clear = $row['kind'] !== $d['kind'];
                $this->db->Exec('UPDATE widgets SET label = ?, description = ?, kind = ?, sizes = ?, source = ?, refresh = ?, seen_at = ?' . ($clear ? ", content = NULL, rev = '', content_at = NULL" : '') . ' WHERE id = ?',
                    [$d['label'], $d['description'], $d['kind'], json_encode($d['sizes']), $d['source'], $d['refresh'], Clock::Stamp(), (int)$row['id']]);
                // A placement at a size the widget no longer offers moves to its first one.
                $this->db->Exec('UPDATE placements SET size = ? WHERE widget_id = ? AND size NOT IN (SELECT value FROM json_each(?))',
                    [$d['sizes'][0], (int)$row['id'], json_encode($d['sizes'])]);
            }
        }
        if ($removeOthers)
            $this->db->Exec('DELETE FROM widgets WHERE app_id = ? AND name NOT IN (SELECT value FROM json_each(?))', [$appId, json_encode($names)]);
    }

    /**
     * A page of the widget's own app to open it at ("/#/watch/5", "/notes?id=3"), or null when it isn't one: a path
     * only (never another host: no "//" at the start), no backslash, spaces or control characters, up to 500 bytes. The
     * app's launcher checks the same (phpxe-desktop's --phpxe-page).
     */
    public static function Page(mixed $page): ?string
    {
        return is_string($page) && strlen($page) <= 500 && preg_match('~^/(?!/)[^\s\\\\\x00-\x1f\x7f]*$~', $page) ? $page : null;
    }

    /**
     * Content for a widget of $kind, checked and reduced to what xe-widget keeps. Throws ApiError (bad_request,
     * too_large) when it breaks a rule.
     */
    public static function Content(string $kind, mixed $in): array
    {
        if (!is_array($in))
            throw new ApiError('bad_request', 'Send the widget\'s content as an object.', 422);
        if ($kind === 'html')
        {
            $html = $in['html'] ?? null;
            if (!is_string($html) || trim($html) === '')
                throw new ApiError('bad_request', 'An html widget sends {html, css}: "html" is what it shows.', 422);
            $css = (string)($in['css'] ?? '');
            if (strlen($css) > self::MAX_CSS)
                throw new ApiError('too_large', 'The css is over ' . (self::MAX_CSS >> 10) . ' KB.', 413);
            // Ways out of the frame the sandbox and its policy don't close: a refresh to another address, a base for
            // every link. A widget is a drawing, not a page that leaves.
            foreach ([$html, $css] as $text)
                if (preg_match('~<\s*(meta\b[^>]*http-equiv|base\b)~i', $text))
                    throw new ApiError('bad_request', 'A widget may not use <meta http-equiv> or <base>: it stays a drawing inside the board.', 422);
            $out = ['html' => $html, 'css' => $css];
        }
        else
        {
            $slides = $in['slides'] ?? null;
            if (!is_array($slides) || !array_is_list($slides) || $slides === [] || count($slides) > self::MAX_SLIDES)
                throw new ApiError('bad_request', 'A slides widget sends {slides: [{title, text, image, open}], interval}: 1 to ' . self::MAX_SLIDES . ' slides.', 422);
            $list = [];
            foreach ($slides as $i => $s)
            {
                if (!is_array($s))
                    throw new ApiError('bad_request', 'Slide ' . ($i + 1) . ' isn\'t an object.', 422);
                $image = (string)($s['image'] ?? '');
                if ($image !== '')
                {
                    if (strlen($image) > self::MAX_IMAGE)
                        throw new ApiError('too_large', 'Slide ' . ($i + 1) . '\'s picture is over ' . (self::MAX_IMAGE >> 10) . ' KB.', 413);
                    if (!preg_match('~^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/]+={0,2}$~', $image))
                        throw new ApiError('bad_request', 'Slide ' . ($i + 1) . '\'s picture is a data: URL of a PNG, JPEG, GIF or WebP (never an address: the board doesn\'t go online).', 422);
                }
                $open = $s['open'] ?? true;
                $page = null;
                if (is_string($open))
                {
                    $page = self::Page($open) ?? throw new ApiError('bad_request', 'Slide ' . ($i + 1) . '\'s "open" is true, false or a page of your app, such as "/#/watch/5".', 422);
                    $open = true;
                }
                $slide = [
                    'title' => trim(mb_substr((string)($s['title'] ?? ''), 0, 120)),
                    'text' => trim(mb_substr((string)($s['text'] ?? ''), 0, 400)),
                    'image' => $image,
                    'open' => (bool)$open,
                    'page' => $page,
                ];
                if ($slide['title'] === '' && $slide['text'] === '' && $image === '')
                    throw new ApiError('bad_request', 'Slide ' . ($i + 1) . ' is empty: give it a title, text or a picture.', 422);
                $list[] = $slide;
            }
            $interval = (int)($in['interval'] ?? self::DEFAULT_INTERVAL);
            $out = ['slides' => $list, 'interval' => max(self::MIN_INTERVAL, min(self::MAX_INTERVAL, $interval))];
        }
        if (strlen(json_encode($out)) > self::MAX_CONTENT)
            throw new ApiError('too_large', 'A widget\'s content may weigh up to ' . (self::MAX_CONTENT >> 10) . ' KB.', 413);
        return $out;
    }

    /** An app sends a widget's content. @return array the widget (as the app sees it) */
    public function Push(array $app, string $name, mixed $in): array
    {
        $w = $this->db->One('SELECT * FROM widgets WHERE app_id = ? AND name = ?', [$app['id'], $name])
            ?? throw new ApiError('not_found', "You didn't offer a widget called \"$name\" in your hello.", 404);
        $last = Clock::Time($w['content_at']);
        if ($last !== null && Clock::Now() - $last < self::MIN_PUSH)
            throw new ApiError('too_often', 'A widget\'s content may change at most every ' . self::MIN_PUSH . ' seconds.', 429);
        $this->Store((int)$w['id'], self::Content($w['kind'], $in));
        return $this->ForApp((int)$w['id']);
    }

    private function Store(int $id, array $content): void
    {
        $json = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->db->Exec('UPDATE widgets SET content = ?, rev = ?, content_at = ? WHERE id = ?', [$json, substr(sha1($json), 0, 12), Clock::Stamp(), $id]);
    }

    /** A widget as its app sees it: name, kind, whether it's on the board and at what size. */
    public function ForApp(int $id): array
    {
        $w = $this->db->One('SELECT w.name, w.kind, w.content_at, p.size FROM widgets w LEFT JOIN placements p ON p.widget_id = w.id WHERE w.id = ?', [$id]);
        return ['name' => $w['name'], 'kind' => $w['kind'], 'placed' => $w['size'] !== null, 'size' => $w['size'], 'updated' => $w['content_at']];
    }

    /** What an app hears about its widgets (GET /v1/status). */
    public function StatusFor(int $appId): array
    {
        return array_map(fn($r) => $this->ForApp((int)$r['id']), $this->db->All('SELECT id FROM widgets WHERE app_id = ? ORDER BY name', [$appId]));
    }

    /** An app's widgets for the window (no content). */
    public function OfApp(int $appId): array
    {
        return array_map(fn($r) => self::View($r), $this->db->All(
            'SELECT w.*, p.id AS placement_id, p.size AS placed_size FROM widgets w LEFT JOIN placements p ON p.widget_id = w.id WHERE w.app_id = ? ORDER BY w.label COLLATE NOCASE', [$appId]));
    }

    public function Get(int $id): ?array
    {
        $r = $this->db->One('SELECT w.*, a.slug AS app_slug, a.name AS app_name, a.status AS app_status FROM widgets w JOIN apps a ON a.id = w.app_id WHERE w.id = ?', [$id]);
        return $r === null ? null : self::View($r);
    }

    /**
     * Reads pulled widgets that are on the board and due (at most $max, the stalest first), from their running apps.
     * An app that isn't running is skipped (its widget keeps what it showed). @return int how many were read
     */
    public function PullDue(int $max = 4): int
    {
        $due = $this->db->All(
            "SELECT w.id, w.kind, w.source, w.refresh, w.pulled_at, a.slug FROM widgets w
             JOIN apps a ON a.id = w.app_id JOIN placements p ON p.widget_id = w.id
             WHERE a.status = 'allowed' AND w.source <> '' ORDER BY COALESCE(w.pulled_at, '') LIMIT 50");
        $done = 0;
        foreach ($due as $w)
        {
            if ($done >= $max)
                break;
            $last = Clock::Time($w['pulled_at']);
            if ($last !== null && Clock::Now() - $last < (int)$w['refresh'])
                continue;
            $this->db->Exec('UPDATE widgets SET pulled_at = ? WHERE id = ?', [Clock::Stamp(), (int)$w['id']]);
            $done++;
            try
            {
                $answer = self::Fetch($w['slug'], $w['source']);
                if ($answer === null)
                    continue;
                $this->Store((int)$w['id'], self::Content($w['kind'], $answer));
                $this->db->Exec("UPDATE widgets SET pull_error = '' WHERE id = ?", [(int)$w['id']]);
            }
            catch (\Throwable $e)
            {
                $this->db->Exec('UPDATE widgets SET pull_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 300), (int)$w['id']]);
            }
        }
        return $done;
    }

    /** The app's answer at $path on its local API (null when it isn't running). */
    private static function Fetch(string $app, string $path): mixed
    {
        if (self::$fetch)
            return (self::$fetch)($app, $path);
        $api = \Phpxe\Desktop\LocalApi::Find($app);
        return $api?->Request('GET', $path, null, 4);
    }

    public static function View(array $r): array
    {
        $out = [
            'id' => (int)$r['id'],
            'app_id' => (int)$r['app_id'],
            'name' => $r['name'],
            'label' => $r['label'],
            'description' => $r['description'],
            'kind' => $r['kind'],
            'sizes' => json_decode($r['sizes'], true) ?: ['1x1'],
            'source' => $r['source'],
            'refresh' => (int)$r['refresh'],
            'rev' => $r['rev'],
            'updated' => $r['content_at'],
            'pull_error' => $r['pull_error'],
        ];
        foreach (['app_slug', 'app_name', 'app_status'] as $k)
            if (array_key_exists($k, $r))
                $out[$k] = $r[$k];
        if (array_key_exists('placement_id', $r))
            $out['placed'] = $r['placement_id'] !== null ? ['id' => (int)$r['placement_id'], 'size' => $r['placed_size']] : null;
        return $out;
    }
}
