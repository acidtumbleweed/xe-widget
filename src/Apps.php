<?php

namespace XeWidget;

/**
 * Apps that offer widgets. An app says hello with its phpxe-desktop id (reverse-DNS, e.g. com.example.clocks), its
 * name and the widgets it offers; it gets a key it keeps and sends with every request (X-Xe-Widget-Key). A new app waits
 * (`pending`) until the person allows it; nothing of a pending or blocked app shows on the board. Saying hello again
 * without the key (a lost key, or another program using the same id) issues a new key and puts it back to waiting:
 * an id can't be taken over without the person noticing. Only the key's hash is stored.
 */
final class Apps
{
    public const STATUSES = ['pending', 'allowed', 'blocked'];

    public function __construct(private Db $db, private Widgets $widgets)
    {
    }

    /**
     * Hello from an app. @return array{app: array, key: ?string, new: bool} — key is set only when one was issued
     * (keep it), new when it starts waiting for the person.
     */
    public function Hello(array $in, ?string $key): array
    {
        $slug = trim((string)($in['app'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,99}$/', $slug))
            throw new ApiError('bad_request', '"app" must be your app\'s id (its phpxe-desktop.json "id"), such as com.example.clocks.', 422);
        $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80));
        if ($name === '')
            throw new ApiError('bad_request', '"name" is your app\'s name, as people know it.', 422);
        $description = trim(mb_substr((string)($in['description'] ?? ''), 0, 300));
        $list = $in['widgets'] ?? [];
        if (!is_array($list) || !array_is_list($list) || count($list) > Widgets::MAX_PER_APP)
            throw new ApiError('bad_request', '"widgets" is a list of up to ' . Widgets::MAX_PER_APP . ' widgets.', 422);
        $declared = [];
        foreach ($list as $w)
        {
            $d = Widgets::Declaration($w);
            if (isset($declared[$d['name']]))
                throw new ApiError('bad_request', "Two widgets are called \"{$d['name']}\".", 422);
            $declared[$d['name']] = $d;
        }

        return $this->db->Write(function (Db $db) use ($slug, $name, $description, $declared, $key) {
            $row = $db->One('SELECT * FROM apps WHERE slug = ?', [$slug]);
            $issued = null;
            $new = false;
            if ($row === null)
            {
                $issued = self::NewKey();
                $id = $db->Exec('INSERT INTO apps (slug, name, description, key_hash, status, created_at, seen_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$slug, $name, $description, self::Hash($issued), 'pending', Clock::Stamp(), Clock::Stamp()]);
                $new = true;
            }
            else
            {
                $id = (int)$row['id'];
                if ($key === null || $key === '' || !hash_equals($row['key_hash'], self::Hash($key)))
                {
                    $issued = self::NewKey();
                    $status = $row['status'] === 'blocked' ? 'blocked' : 'pending';
                    $db->Exec('UPDATE apps SET key_hash = ?, status = ? WHERE id = ?', [self::Hash($issued), $status, $id]);
                    $new = $status === 'pending';
                }
                $db->Exec('UPDATE apps SET name = ?, description = ?, seen_at = ? WHERE id = ?', [$name, $description, Clock::Stamp(), $id]);
            }
            $this->widgets->Declare($id, array_values($declared));
            return ['app' => $this->Get($id), 'key' => $issued, 'new' => $new];
        });
    }

    /** The app a key belongs to, or null. */
    public function ByKey(?string $key): ?array
    {
        if ($key === null || $key === '')
            return null;
        $row = $this->db->One('SELECT * FROM apps WHERE key_hash = ?', [self::Hash($key)]);
        return $row === null ? null : self::View($row);
    }

    public function Get(int $id): ?array
    {
        $row = $this->db->One('SELECT * FROM apps WHERE id = ?', [$id]);
        return $row === null ? null : self::View($row);
    }

    /** Every app, waiting ones first, each with its widgets. */
    public function List(): array
    {
        $rows = $this->db->All("SELECT * FROM apps ORDER BY CASE status WHEN 'pending' THEN 0 WHEN 'allowed' THEN 1 ELSE 2 END, name COLLATE NOCASE");
        return array_map(fn($r) => self::View($r) + ['widgets' => $this->widgets->OfApp((int)$r['id'])], $rows);
    }

    public function SetStatus(int $id, string $status): void
    {
        if (!in_array($status, self::STATUSES, true))
            throw new \InvalidArgumentException('An app is pending, allowed or blocked.');
        if ($this->Get($id) === null)
            throw new \InvalidArgumentException('There\'s no such app.');
        $this->db->Exec('UPDATE apps SET status = ? WHERE id = ?', [$status, $id]);
    }

    /** Forgets an app, its widgets and where they were (it may say hello again and wait for the person). */
    public function Delete(int $id): void
    {
        $this->db->Exec('DELETE FROM apps WHERE id = ?', [$id]);
    }

    public function Waiting(): int
    {
        return (int)$this->db->Value("SELECT COUNT(*) FROM apps WHERE status = 'pending'");
    }

    public function Seen(int $id): void
    {
        $this->db->Exec('UPDATE apps SET seen_at = ? WHERE id = ?', [Clock::Stamp(), $id]);
    }

    private static function View(array $row): array
    {
        unset($row['key_hash']);
        $row['id'] = (int)$row['id'];
        return $row;
    }

    private static function NewKey(): string
    {
        return 'xw_' . bin2hex(random_bytes(24));
    }

    private static function Hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
