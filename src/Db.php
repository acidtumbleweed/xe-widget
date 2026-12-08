<?php

namespace XeWidget;

/**
 * The app's SQLite database (widget.sqlite in its data folder), through the sqlite3 extension (the bundled PHP has no
 * pdo_sqlite). WAL + a busy timeout: several PHP workers answer at once. The schema is created and upgraded in place
 * by `VERSION` steps in Migrate().
 */
final class Db
{
    public const VERSION = 3;
    private \SQLite3 $db;

    public function __construct(string $file)
    {
        @mkdir(dirname($file), 0700, true);
        $this->db = new \SQLite3($file);
        @chmod($file, 0600);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(10000);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->Migrate();
    }

    private function Migrate(): void
    {
        $have = (int)$this->db->querySingle('PRAGMA user_version');
        if ($have >= self::VERSION)
            return;
        $this->db->exec('BEGIN IMMEDIATE');
        $have = (int)$this->db->querySingle('PRAGMA user_version');
        if ($have < 1)
        {
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS apps (
                    id INTEGER PRIMARY KEY,
                    slug TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    description TEXT NOT NULL DEFAULT '',
                    key_hash TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    created_at TEXT NOT NULL,
                    seen_at TEXT
                );
                CREATE TABLE IF NOT EXISTS widgets (
                    id INTEGER PRIMARY KEY,
                    app_id INTEGER NOT NULL REFERENCES apps(id) ON DELETE CASCADE,
                    name TEXT NOT NULL,
                    label TEXT NOT NULL DEFAULT '',
                    description TEXT NOT NULL DEFAULT '',
                    kind TEXT NOT NULL DEFAULT 'html',
                    sizes TEXT NOT NULL DEFAULT '["1x1"]',
                    source TEXT NOT NULL DEFAULT '',
                    refresh INTEGER NOT NULL DEFAULT 0,
                    content TEXT,
                    rev TEXT NOT NULL DEFAULT '',
                    content_at TEXT,
                    pulled_at TEXT,
                    pull_error TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL,
                    seen_at TEXT,
                    UNIQUE (app_id, name)
                );
                CREATE TABLE IF NOT EXISTS placements (
                    id INTEGER PRIMARY KEY,
                    widget_id INTEGER NOT NULL UNIQUE REFERENCES widgets(id) ON DELETE CASCADE,
                    pos INTEGER NOT NULL DEFAULT 0,
                    size TEXT NOT NULL,
                    interval INTEGER,
                    paused INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
                SQL);
        }
        if ($have < 2)
        {
            // Widgets live on the desktop, each in a window of its own: where its top left corner is (NULL = not
            // placed yet: Desk::Place finds it a free spot).
            $this->db->exec('ALTER TABLE placements ADD COLUMN x INTEGER');
            $this->db->exec('ALTER TABLE placements ADD COLUMN y INTEGER');
        }
        if ($have < 3)
        {
            // Apps found on this computer (Scan): the installed version whose widgets were last read from its
            // installed.json. An app found but never heard from has key_hash '' (its first hello gets a key).
            $this->db->exec("ALTER TABLE apps ADD COLUMN found_version TEXT NOT NULL DEFAULT ''");
        }
        $this->db->exec('PRAGMA user_version = ' . self::VERSION);
        $this->db->exec('COMMIT');
    }

    /** @return list<array<string, mixed>> */
    public function All(string $sql, array $args = []): array
    {
        $r = $this->Run($sql, $args);
        $rows = [];
        while (($row = $r->fetchArray(SQLITE3_ASSOC)) !== false)
            $rows[] = $row;
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function One(string $sql, array $args = []): ?array
    {
        $row = $this->Run($sql, $args)->fetchArray(SQLITE3_ASSOC);
        return $row === false ? null : $row;
    }

    public function Value(string $sql, array $args = []): mixed
    {
        $row = $this->Run($sql, $args)->fetchArray(SQLITE3_NUM);
        return $row === false ? null : $row[0];
    }

    /** Runs a change; returns the new row's id for an INSERT. */
    public function Exec(string $sql, array $args = []): int
    {
        $this->Run($sql, $args);
        return $this->db->lastInsertRowID();
    }

    /** $fn inside BEGIN IMMEDIATE (one writer at a time, from the start). */
    public function Write(callable $fn): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try
        {
            $out = $fn($this);
            $this->db->exec('COMMIT');
            return $out;
        }
        catch (\Throwable $e)
        {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function Setting(string $key, mixed $default = null): mixed
    {
        $v = $this->Value('SELECT value FROM settings WHERE key = ?', [$key]);
        return $v === null ? $default : json_decode($v, true);
    }

    public function SetSetting(string $key, mixed $value): void
    {
        if ($value === null)
            $this->Exec('DELETE FROM settings WHERE key = ?', [$key]);
        else
            $this->Exec('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value', [$key, json_encode($value)]);
    }

    private function Run(string $sql, array $args): \SQLite3Result
    {
        $st = $this->db->prepare($sql);
        foreach (array_values($args) as $i => $v)
            $st->bindValue($i + 1, $v, match (true) {
                is_int($v), is_bool($v) => SQLITE3_INTEGER,
                is_float($v) => SQLITE3_FLOAT,
                $v === null => SQLITE3_NULL,
                default => SQLITE3_TEXT,
            });
        return $st->execute();
    }
}
