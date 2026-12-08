<?php

namespace XeWidget;

/**
 * Opens the app a widget belongs to: its installed file, found the way xe-market finds it (installed.json in
 * ~/.local/share/phpxe-desktop/apps/<id>/, else /opt/phpxe-desktop/<id>/), started on its own. A single-instance app
 * that is running already just shows its window (phpxe-desktop sends a second start to the running copy). Only ever
 * an app's own id from the database and the file its install recorded: never a path or a command from a widget.
 */
final class Launcher
{
    /** Tests replace this: fn(string $file, array $args): bool. */
    public static ?\Closure $start = null;
    /** Tests point these somewhere else. */
    public static ?string $userDir = null;
    public static string $systemDir = '/opt/phpxe-desktop';

    /** The installed file of app $id, or null. */
    public static function File(string $id): ?string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,99}$/', $id))
            return null;
        foreach (self::Dirs() as $dir)
        {
            $r = json_decode((string)@file_get_contents("$dir/$id/installed.json"), true);
            if (!is_array($r) || ($r['id'] ?? null) !== $id || !is_string($r['file'] ?? null))
                continue;
            if (($r['kind'] ?? 'window') === 'console')
                return null;
            if (is_file($r['file']) && is_executable($r['file']))
                return $r['file'];
        }
        return null;
    }

    /** Where installed apps are recorded: this user's folder first, then the system's. */
    public static function Dirs(): array
    {
        return array_values(array_filter([self::$userDir ?? (getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share') . '/phpxe-desktop/apps', self::$systemDir], fn($d) => $d !== ''));
    }

    /**
     * Starts (or shows) app $id, at $page when given (a page of that app, checked by Widgets::Page: phpxe-desktop's
     * --phpxe-page; a running app's window goes there; apps built before phpxe-desktop 0.5.12 ignore it and just open).
     * Throws \RuntimeException with what to tell the person.
     */
    public static function Open(string $id, string $name, ?string $page = null): void
    {
        $file = self::File($id) ?? throw new \RuntimeException("$name isn't installed on this computer, so xe-widget can't open it.");
        $args = $page !== null && Widgets::Page($page) !== null ? ["--phpxe-page=$page"] : [];
        if (self::$start)
        {
            if (!(self::$start)($file, $args))
                throw new \RuntimeException("$name couldn't be started.");
            return;
        }
        $null = ['file', '/dev/null', 'r+'];
        $argv = is_executable('/usr/bin/setsid') || is_executable('/bin/setsid') ? ['setsid', '-f', $file, ...$args] : [$file, ...$args];
        $p = @proc_open($argv, [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, self::Env());
        if (!is_resource($p))
            throw new \RuntimeException("$name couldn't be started.");
        if ($argv[0] === 'setsid')
            proc_close($p);
    }

    /** The environment for another app: our launcher's PHPXE_* and our bundled PHP's settings left out. */
    private static function Env(): array
    {
        $env = [];
        foreach (getenv() as $k => $v)
            if (!str_starts_with((string)$k, 'PHPXE_'))
                $env[$k] = $v;
        $rt = dirname(PHP_BINARY, 2);
        if (is_file("$rt/runtime.json"))
        {
            if (($env['PHP_INI_SCAN_DIR'] ?? null) === '')
                unset($env['PHP_INI_SCAN_DIR']);
            if (isset($env['LD_LIBRARY_PATH']))
            {
                $libs = array_filter(explode(':', $env['LD_LIBRARY_PATH']), fn($d) => $d !== '' && !str_starts_with($d, "$rt/"));
                if ($libs)
                    $env['LD_LIBRARY_PATH'] = implode(':', $libs);
                else
                    unset($env['LD_LIBRARY_PATH']);
            }
        }
        return $env;
    }
}
