<?php

namespace XeWidget;

/**
 * Finds the apps on this computer that offer widgets, without starting them: phpxe-desktop copies a manifest's
 * `offers` into the app's installed.json, and an app lists its widgets there under xe-widget's id:
 *
 *   "offers": {"com.acidtumbleweed.xewidget": {"description": "…", "widgets": [{name, label, kind, sizes, …}]}}
 *
 * The same declarations as a hello (Widgets::Declaration). Each found app goes through Apps::Found: a new one waits for
 * the person like an app that said hello. Only the folders phpxe-desktop installs into (Launcher::Dirs), only records
 * whose id is their folder's name; this user's copy of an app wins over the system's. Reading is cheap (a few small
 * files), so the window scans whenever it loads the board or the apps.
 */
final class Scan
{
    public const ID = 'com.acidtumbleweed.xewidget';
    /** installed.json files larger than this aren't read. */
    public const MAX_RECORD = 262_144;

    public function __construct(private Apps $apps)
    {
    }

    /** @return array{found: int, problems: array<string, string>} new apps, and apps whose offer couldn't be read (id => why) */
    public function Run(): array
    {
        $found = 0;
        $problems = [];
        $seen = [self::ID => true];
        foreach (Launcher::Dirs() as $dir)
            foreach (glob(rtrim($dir, '/') . '/*/installed.json') ?: [] as $file)
            {
                $id = basename(dirname($file));
                if (isset($seen[$id]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,99}$/', $id) || @filesize($file) > self::MAX_RECORD)
                    continue;
                $r = json_decode((string)@file_get_contents($file), true);
                if (!is_array($r) || ($r['id'] ?? null) !== $id)
                    continue;
                $offer = $r['offers'][self::ID] ?? null;
                if ($offer === null)
                    continue;
                $seen[$id] = true;
                $name = trim(mb_substr(is_string($r['name'] ?? null) ? $r['name'] : '', 0, 80)) ?: $id;
                try
                {
                    $declared = self::Declared($offer);
                    $description = is_array($offer) && is_string($offer['description'] ?? null) ? trim(mb_substr($offer['description'], 0, 300)) : '';
                    $version = is_string($r['version'] ?? null) ? $r['version'] : '';
                    if ($this->apps->Found($id, $name, $description, $declared, $version))
                        $found++;
                }
                catch (ApiError $e)
                {
                    $problems[$id] = "$name: " . $e->getMessage();
                }
            }
        return ['found' => $found, 'problems' => $problems];
    }

    /** The widgets an offer lists, checked like a hello's. */
    private static function Declared(mixed $offer): array
    {
        $list = is_array($offer) ? ($offer['widgets'] ?? null) : null;
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > Widgets::MAX_PER_APP)
            throw new ApiError('bad_request', 'its offer for xe-widget is {"widgets": [...]}: 1 to ' . Widgets::MAX_PER_APP . ' widgets.', 422);
        $declared = [];
        foreach ($list as $w)
        {
            $d = Widgets::Declaration($w);
            if (isset($declared[$d['name']]))
                throw new ApiError('bad_request', "two widgets are called \"{$d['name']}\".", 422);
            $declared[$d['name']] = $d;
        }
        return array_values($declared);
    }
}
