<?php

/*
 * xe-widget's tests: the real database in a temp folder, then the real router under php -S with the client.
 * php tests/run.php
 */

use XeWidget\ApiError;
use XeWidget\Apps;
use XeWidget\Board;
use XeWidget\Clock;
use XeWidget\Db;
use XeWidget\Desk;
use XeWidget\Launcher;
use XeWidget\Scan;
use XeWidget\Widgets;
use XeWidget\Client\XeWidget;
use XeWidget\Client\XeWidgetError;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../client/XeWidget.php';

$tmp = sys_get_temp_dir() . '/xe-widget-test-' . getmypid();
@mkdir($tmp, 0700, true);
register_shutdown_function(function () use ($tmp) {
    if (str_starts_with($tmp, sys_get_temp_dir() . '/xe-widget-test-'))
        exec('rm -rf ' . escapeshellarg($tmp));
});
Clock::$now = strtotime('2026-12-08 15:00:00 UTC');

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try
    {
        $fn();
        $passed++;
        echo "ok   $name\n";
    }
    catch (\Throwable $e)
    {
        $failed++;
        echo "FAIL $name\n     " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function ok(bool $v, string $what = ''): void
{
    if (!$v)
        throw new \RuntimeException("not true: $what");
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new \RuntimeException("$what\n     want " . json_encode($want) . "\n     got  " . json_encode($got));
}
function refused(callable $fn, string $type): ApiError
{
    try
    {
        $fn();
    }
    catch (ApiError $e)
    {
        if ($e->type !== $type)
            throw new \RuntimeException("refused as {$e->type} ({$e->getMessage()}), not $type");
        return $e;
    }
    throw new \RuntimeException("not refused (wanted $type)");
}
function rejected(callable $fn, string $contains = ''): void
{
    try
    {
        $fn();
    }
    catch (\InvalidArgumentException $e)
    {
        if ($contains !== '' && !str_contains($e->getMessage(), $contains))
            throw new \RuntimeException("rejected with \"{$e->getMessage()}\", not about \"$contains\"");
        return;
    }
    throw new \RuntimeException('not rejected');
}

/** A fresh database and its pieces. */
function fresh(): array
{
    global $tmp;
    static $n = 0;
    $db = new Db("$tmp/db" . (++$n) . '.sqlite');
    $widgets = new Widgets($db);
    return [$db, new Apps($db, $widgets), $widgets, new Board($db)];
}

const CLOCKS = [
    ['name' => 'home', 'label' => 'Clock: home', 'kind' => 'html', 'sizes' => ['1x1', '2x1']],
    ['name' => 'tips', 'label' => 'Tips', 'kind' => 'slides', 'sizes' => ['2x1', '2x2']],
];
const PIXEL = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

// region apps

test('hello: a key once, waiting for the person; a hello without the key waits again', function () {
    [, $apps, $widgets] = fresh();
    $r = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], null);
    ok($r['new'] && str_starts_with($r['key'], 'xw_'), 'a key');
    same('pending', $r['app']['status']);
    same(2, count($widgets->OfApp($r['app']['id'])));
    $apps->SetStatus($r['app']['id'], 'allowed');
    $again = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], $r['key']);
    ok($again['key'] === null && !$again['new'], 'the same key keeps it');
    same('allowed', $again['app']['status']);
    $other = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], 'xw_wrong');
    ok($other['key'] !== null && $other['new'], 'another key');
    same('pending', $other['app']['status'], 'without the right key it waits for the person again');
    same(null, $apps->ByKey($r['key']), 'the old key is gone');
    ok(!array_key_exists('key_hash', $apps->ByKey($other['key'])), 'no hash in views');
});

test('hello: a blocked app stays blocked whatever key it brings', function () {
    [, $apps] = fresh();
    $r = $apps->Hello(['app' => 'com.example.x', 'name' => 'X', 'widgets' => []], null);
    $apps->SetStatus($r['app']['id'], 'blocked');
    same('blocked', $apps->Hello(['app' => 'com.example.x', 'name' => 'X', 'widgets' => []], null)['app']['status']);
});

test('hello: declarations are checked', function () {
    [, $apps] = fresh();
    $hello = fn($w) => $apps->Hello(['app' => 'com.example.y', 'name' => 'Y', 'widgets' => [$w]], null);
    refused(fn() => $apps->Hello(['app' => '../etc', 'name' => 'Y'], null), 'bad_request');
    refused(fn() => $apps->Hello(['app' => 'com.example.y', 'name' => ''], null), 'bad_request');
    refused(fn() => $hello(['name' => 'a b']), 'bad_request');
    refused(fn() => $hello(['name' => 'a', 'kind' => 'video']), 'bad_request');
    refused(fn() => $hello(['name' => 'a', 'sizes' => ['9x9']]), 'bad_request');
    refused(fn() => $hello(['name' => 'a', 'sizes' => []]), 'bad_request');
    refused(fn() => $hello(['name' => 'a', 'source' => '/v1/w', 'refresh' => 5]), 'bad_request');
    refused(fn() => $hello(['name' => 'a', 'source' => '/v1/../x', 'refresh' => 60]), 'bad_request');
    refused(fn() => $hello(['name' => 'a', 'source' => 'http://x/y', 'refresh' => 60]), 'bad_request');
    refused(fn() => $apps->Hello(['app' => 'com.example.y', 'name' => 'Y', 'widgets' => [['name' => 'a'], ['name' => 'a']]], null), 'bad_request');
    refused(fn() => $apps->Hello(['app' => 'com.example.y', 'name' => 'Y', 'widgets' => array_fill(0, Widgets::MAX_PER_APP + 1, ['name' => 'a'])], null), 'bad_request');
    $ok = $hello(['name' => 'a', 'source' => '/v1/widgets/a', 'refresh' => 60]);
    same('pending', $ok['app']['status']);
});

// endregion

// region content

test('html content: kept as sent, but no way out of the frame', function () {
    $c = Widgets::Content('html', ['html' => '<b>12:00</b><script>tick()</script>', 'css' => 'b{font-size:40px}', 'extra' => 'dropped']);
    same(['html' => '<b>12:00</b><script>tick()</script>', 'css' => 'b{font-size:40px}'], $c);
    refused(fn() => Widgets::Content('html', ['html' => '']), 'bad_request');
    refused(fn() => Widgets::Content('html', ['html' => '<meta http-equiv="refresh" content="0;url=https://example.com">']), 'bad_request');
    refused(fn() => Widgets::Content('html', ['html' => '<META  HTTP-EQUIV=Content-Security-Policy content="x">']), 'bad_request');
    refused(fn() => Widgets::Content('html', ['html' => '<base href="https://example.com/">']), 'bad_request');
    refused(fn() => Widgets::Content('html', ['html' => 'x', 'css' => str_repeat('a', Widgets::MAX_CSS + 1)]), 'too_large');
    refused(fn() => Widgets::Content('html', ['html' => str_repeat('a', Widgets::MAX_CONTENT + 1)]), 'too_large');
});

test('slides: pictures only as data: URLs, speed kept within the rules', function () {
    $c = Widgets::Content('slides', ['slides' => [['title' => ' Watch next ', 'text' => 'A film', 'image' => PIXEL], ['title' => 'Two', 'open' => false]], 'interval' => 1]);
    same('Watch next', $c['slides'][0]['title']);
    same(true, $c['slides'][0]['open']);
    same(false, $c['slides'][1]['open']);
    same(Widgets::MIN_INTERVAL, $c['interval'], 'too fast is slowed down');
    same(Widgets::MAX_INTERVAL, Widgets::Content('slides', ['slides' => [['title' => 'a']], 'interval' => 99999])['interval']);
    refused(fn() => Widgets::Content('slides', ['slides' => [['title' => 'a', 'image' => 'https://example.com/a.jpg']]]), 'bad_request');
    refused(fn() => Widgets::Content('slides', ['slides' => [['title' => 'a', 'image' => 'data:image/svg+xml;base64,PHN2Zz4=']]]), 'bad_request');
    refused(fn() => Widgets::Content('slides', ['slides' => [['title' => 'a', 'image' => 'data:image/png;base64,' . str_repeat('A', Widgets::MAX_IMAGE)]]]), 'too_large');
    refused(fn() => Widgets::Content('slides', ['slides' => [[]]]), 'bad_request');
    refused(fn() => Widgets::Content('slides', ['slides' => []]), 'bad_request');
    refused(fn() => Widgets::Content('slides', ['slides' => array_fill(0, Widgets::MAX_SLIDES + 1, ['title' => 'a'])]), 'bad_request');
});

test('pages: a widget may open its app at one of the app\'s own pages, nothing else', function () {
    foreach (['/', '/#/watch/5', '/notes?id=3&x=%20y', '/a/b#c'] as $ok)
        same($ok, Widgets::Page($ok), $ok);
    foreach (['', 'watch/5', '//evil.example/x', 'https://evil.example/', '/a b', "/a\nb", '/\\evil', '/' . str_repeat('a', 500), 5, null, ['/x']] as $bad)
        same(null, Widgets::Page($bad), json_encode($bad));
    $c = Widgets::Content('slides', ['slides' => [['title' => 'A', 'open' => '/#/watch/5'], ['title' => 'B'], ['title' => 'C', 'open' => false]]]);
    same([[true, '/#/watch/5'], [true, null], [false, null]], array_map(fn($s) => [$s['open'], $s['page']], $c['slides']));
    refused(fn() => Widgets::Content('slides', ['slides' => [['title' => 'A', 'open' => 'https://evil.example/']]]), 'bad_request');
});

test('push: only declared widgets, at most every couple of seconds', function () {
    [, $apps, $widgets] = fresh();
    $r = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], null);
    $w = $widgets->Push($r['app'], 'home', ['html' => '<b>1</b>']);
    same(['name' => 'home', 'kind' => 'html', 'placed' => false, 'size' => null, 'updated' => Clock::Stamp()], $w);
    refused(fn() => $widgets->Push($r['app'], 'home', ['html' => '<b>2</b>']), 'too_often');
    Clock::$now += Widgets::MIN_PUSH;
    $widgets->Push($r['app'], 'home', ['html' => '<b>2</b>']);
    refused(fn() => $widgets->Push($r['app'], 'nope', ['html' => 'x']), 'not_found');
    refused(fn() => $widgets->Push($r['app'], 'tips', ['html' => 'x']), 'bad_request');
});

// endregion

// region the board

test('board: only allowed apps, sizes the widget offers, in the person\'s order', function () {
    [, $apps, $widgets, $board] = fresh();
    $r = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], null);
    [$home, $tips] = array_column($widgets->OfApp($r['app']['id']), 'id');
    // OfApp is sorted by label: "Clock: home" before "Tips".
    rejected(fn() => $board->Add($home), 'Allow its app');
    $apps->SetStatus($r['app']['id'], 'allowed');
    same(2, count($board->Available()));
    rejected(fn() => $board->Add($home, '2x2'), 'comes in');
    $a = $board->Add($home);
    rejected(fn() => $board->Add($home), 'already');
    $b = $board->Add($tips, '2x2');
    same([], $board->Available());
    $view = $board->View();
    same([$a, $b], array_column($view, 'id'));
    same('1x1', $view[0]['size']);
    same(null, $view[0]['content'], 'nothing sent yet');
    $board->Order([$b, $a]);
    same([$b, $a], array_column($board->View(), 'id'));
    rejected(fn() => $board->Order([$a]), 'every widget');
    rejected(fn() => $board->Order([$a, $a]), 'every widget');
    $board->Resize($a, '2x1');
    rejected(fn() => $board->Resize($a, '4x3'), 'comes in');
    $board->SetSlides($b, 12, true);
    $tipsView = $board->View()[0];
    same([12, true], [$tipsView['interval'], $tipsView['paused']]);
    rejected(fn() => $board->SetSlides($b, 1, null), 'Slides turn');
    $widgets->Push($r['app'], 'home', ['html' => '<i>x</i>']);
    same('<i>x</i>', $board->View()[1]['content']['html']);
    same(2, $board->Count());
    // A blocked app's widgets leave the board (and come back when it's allowed again).
    $apps->SetStatus($r['app']['id'], 'blocked');
    same([], $board->View());
    same(0, $board->Count());
    $apps->SetStatus($r['app']['id'], 'allowed');
    same(2, count($board->View()));
    $board->Remove($a);
    same([$b], array_column($board->View(), 'id'));
});

test('board: a hello that drops a widget takes it off; changed sizes and kinds follow', function () {
    [, $apps, $widgets, $board] = fresh();
    $r = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], null);
    $apps->SetStatus($r['app']['id'], 'allowed');
    foreach ($board->Available() as $w)
        $board->Add($w['id'], $w['name'] === 'home' ? '2x1' : null);
    $widgets->Push($r['app'], 'home', ['html' => 'x']);
    // home now comes in 1x1 only, and is slides; tips is gone.
    $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => [['name' => 'home', 'kind' => 'slides', 'sizes' => ['1x1']]]], $r['key']);
    $view = $board->View();
    same(1, count($view));
    same('1x1', $view[0]['size'], 'moved to a size it offers');
    same(null, $view[0]['content'], 'html content isn\'t slides: it starts empty');
});

test('board: settings within their ranges, and a limit on how many', function () {
    [$db, $apps, $widgets, $board] = fresh();
    same(['columns' => 4, 'cell' => 170], $board->Settings());
    $board->SetSettings(['columns' => 6, 'cell' => 200]);
    same(['columns' => 6, 'cell' => 200], $board->Settings());
    rejected(fn() => $board->SetSettings(['columns' => 12]), 'columns');
    rejected(fn() => $board->SetSettings(['cell' => 20]), 'pixels');
    $list = [];
    for ($i = 0; $i < Widgets::MAX_PER_APP; $i++)
        $list[] = ['name' => "w$i"];
    foreach (['a', 'b', 'c'] as $app)
    {
        $r = $apps->Hello(['app' => "com.example.$app", 'name' => $app, 'widgets' => $list], null);
        $apps->SetStatus($r['app']['id'], 'allowed');
    }
    $added = 0;
    foreach ($board->Available() as $w)
    {
        if ($added === Board::MAX_ON_BOARD)
        {
            rejected(fn() => $board->Add($w['id']), 'holds up to');
            break;
        }
        $board->Add($w['id']);
        $added++;
    }
    same(Board::MAX_ON_BOARD, $board->Count());
});

test('pull: due widgets on the board read from their running app, at their pace', function () {
    [, $apps, $widgets, $board] = fresh();
    $r = $apps->Hello(['app' => 'com.example.feed', 'name' => 'Feed', 'widgets' => [
        ['name' => 'news', 'kind' => 'slides', 'source' => '/v1/widgets/news', 'refresh' => 60],
        ['name' => 'off', 'kind' => 'html', 'source' => '/v1/widgets/off', 'refresh' => 60],
    ]], null);
    $apps->SetStatus($r['app']['id'], 'allowed');
    $asked = [];
    Widgets::$fetch = function (string $app, string $path) use (&$asked) {
        $asked[] = "$app $path";
        return match ($path) {
            '/v1/widgets/news' => ['slides' => [['title' => 'Read ' . count($asked)]]],
            default => ['html' => '<meta http-equiv="refresh" content="0">'],
        };
    };
    same(0, $widgets->PullDue(), 'nothing on the board: nothing read');
    foreach ($board->Available() as $w)
        $board->Add($w['id']);
    same(2, $widgets->PullDue());
    $view = array_column($board->View(), null, 'id');
    $news = array_values(array_filter($view, fn($p) => $p['widget']['name'] === 'news'))[0];
    same('Read 1', $news['content']['slides'][0]['title']);
    $off = array_values(array_filter($view, fn($p) => $p['widget']['name'] === 'off'))[0];
    same(null, $off['content'], 'a broken answer isn\'t kept');
    ok(str_contains($off['widget']['pull_error'], 'meta'), 'its reason is kept');
    same(0, $widgets->PullDue(), 'not due again yet');
    Clock::$now += 61;
    Widgets::$fetch = fn() => null; // the app stopped
    same(2, $widgets->PullDue());
    same('Read 1', array_values(array_filter($board->View(), fn($p) => $p['widget']['name'] === 'news'))[0]['content']['slides'][0]['title'], 'it keeps what it showed');
    Widgets::$fetch = null;
});

// endregion

test('launcher: only an installed window app, found by its own id', function () {
    global $tmp;
    Launcher::$userDir = "$tmp/apps";
    Launcher::$systemDir = "$tmp/opt";
    @mkdir("$tmp/apps/com.example.clocks", 0700, true);
    @mkdir("$tmp/apps/com.example.cli", 0700, true);
    @mkdir("$tmp/apps/com.example.liar", 0700, true);
    file_put_contents("$tmp/clocks", "#!/bin/sh\n");
    chmod("$tmp/clocks", 0755);
    file_put_contents("$tmp/apps/com.example.clocks/installed.json", json_encode(['id' => 'com.example.clocks', 'file' => "$tmp/clocks"]));
    file_put_contents("$tmp/apps/com.example.cli/installed.json", json_encode(['id' => 'com.example.cli', 'file' => "$tmp/clocks", 'kind' => 'console']));
    file_put_contents("$tmp/apps/com.example.liar/installed.json", json_encode(['id' => 'com.example.other', 'file' => "$tmp/clocks"]));
    same("$tmp/clocks", Launcher::File('com.example.clocks'));
    same(null, Launcher::File('com.example.cli'));
    same(null, Launcher::File('com.example.liar'));
    same(null, Launcher::File('../apps/com.example.clocks'));
    $started = [];
    Launcher::$start = function (string $file) use (&$started) { $started[] = $file; return true; };
    Launcher::Open('com.example.clocks', 'Clocks');
    same(["$tmp/clocks"], $started);
    $args = null;
    Launcher::$start = function (string $file, array $a) use (&$args) { $args = $a; return true; };
    Launcher::Open('com.example.clocks', 'Clocks', '/#/watch/5');
    same(['--phpxe-page=/#/watch/5'], $args, 'at a page of the app');
    Launcher::Open('com.example.clocks', 'Clocks', '//evil.example/');
    same([], $args, 'never another host');
    try
    {
        Launcher::Open('com.example.gone', 'Gone');
        throw new \LogicException('opened');
    }
    catch (\RuntimeException $e)
    {
        ok(str_contains($e->getMessage(), 'isn\'t installed'), $e->getMessage());
    }
    Launcher::$start = null;
});

// region apps found on this computer

/** An installed.json in $dir/<id>/ offering xe-widget $widgets (null = no offer). */
function installed(string $dir, string $id, string $name, ?array $widgets, string $version = '1.0.0', array $extra = []): void
{
    @mkdir("$dir/$id", 0700, true);
    $r = $extra + ['id' => $id, 'name' => $name, 'version' => $version, 'file' => "$dir/$id/app"];
    if ($widgets !== null)
        $r['offers'] = [Scan::ID => ['description' => "$name's widgets", 'widgets' => $widgets]];
    file_put_contents("$dir/$id/installed.json", json_encode($r));
}

test('scan: apps that offer widgets in their installed.json wait for the person, before they ever run', function () {
    global $tmp;
    [, $apps, $widgets, $board] = fresh();
    Launcher::$userDir = "$tmp/scan-user";
    Launcher::$systemDir = "$tmp/scan-opt";
    installed("$tmp/scan-user", 'com.example.clocks', 'Clocks', CLOCKS);
    installed("$tmp/scan-opt", 'com.example.clocks', 'Clocks (everyone)', [CLOCKS[0]]);
    installed("$tmp/scan-opt", 'com.example.tube', 'Tube', [['name' => 'next', 'kind' => 'slides', 'sizes' => ['2x2']]]);
    installed("$tmp/scan-user", 'com.example.plain', 'Plain', null);
    installed("$tmp/scan-user", 'com.example.bad', 'Bad', [['name' => '../x']]);
    installed("$tmp/scan-user", 'com.example.liar', 'Liar', CLOCKS, '1', ['id' => 'com.example.other']);
    installed("$tmp/scan-user", Scan::ID, 'xe-widget', CLOCKS);
    $scan = new Scan($apps);
    $r = $scan->Run();
    same(2, $r['found'], 'two new apps');
    same(['com.example.bad'], array_keys($r['problems']));
    ok(str_contains($r['problems']['com.example.bad'], 'Bad: '), 'the problem names the app');
    $list = array_column($apps->List(), null, 'slug');
    same(['com.example.clocks', 'com.example.tube'], array_keys($list), 'only apps that offer widgets, not itself, not a record under another id');
    same(['Clocks', 'pending', false, "Clocks's widgets"], [$list['com.example.clocks']['name'], $list['com.example.clocks']['status'], $list['com.example.clocks']['ran'], $list['com.example.clocks']['description']], 'this user\'s copy wins');
    same(2, count($list['com.example.clocks']['widgets']));
    same(0, $scan->Run()['found'], 'found once');

    // Allowed and placed before the app ever ran: it waits for its content.
    $id = $list['com.example.clocks']['id'];
    $apps->SetStatus($id, 'allowed');
    $board->Add((int)$widgets->OfApp($id)[0]['id']);
    same([null], array_column($board->View(), 'content'));

    // Its first hello: a key, and it stays allowed (the person already said yes).
    $hello = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], null);
    ok($hello['key'] !== null && !$hello['new'], 'a key, nothing new to ask');
    same(['allowed', true], [$hello['app']['status'], $hello['app']['ran']]);
    same(1, $board->Count(), 'still on the board');
    $again = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => CLOCKS], null);
    same('pending', $again['app']['status'], 'after that, a hello without its key waits for the person again');
    $apps->SetStatus($id, 'allowed');

    // An update: its widgets are read again, but for an app that has run, nothing it said at run time is taken away.
    $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => [...CLOCKS, ['name' => 'extra']]], $again['key']);
    installed("$tmp/scan-user", 'com.example.clocks', 'Clocks', [['name' => 'home', 'label' => 'Home clock', 'sizes' => ['2x1']]], '1.1.0');
    $scan->Run();
    $w = array_column($widgets->OfApp($id), null, 'name');
    same(['extra', 'home', 'tips'], array_keys($w), 'nothing taken away');
    same('Home clock', $w['home']['label']);
    same('2x1', $board->View()[0]['size'], 'the placement follows its sizes');

    // A blocked app found again stays blocked; one that never ran follows its installed list.
    $tube = $list['com.example.tube']['id'];
    $apps->SetStatus($tube, 'blocked');
    installed("$tmp/scan-opt", 'com.example.tube', 'Tube', [['name' => 'later', 'kind' => 'slides']], '2.0');
    $scan->Run();
    same('blocked', $apps->Get($tube)['status']);
    same(['later'], array_column($widgets->OfApp($tube), 'name'));
    Launcher::$userDir = null;
    Launcher::$systemDir = '/opt/phpxe-desktop';
});

// endregion

// region over HTTP, with the client

test('desk: each widget a window of its own, at a free spot, opened and closed with the board', function () {
    [$db, $apps, , $board] = fresh();
    $calls = [];
    $open = [];
    Desk::$windows = function (string $cmd, array $args) use (&$calls, &$open) {
        $calls[] = [$cmd, $args];
        if ($cmd === 'window.list')
            return array_map(fn($l) => ['label' => $l, 'desktop' => $l !== 'main'], ['main', ...array_keys($open)]);
        if ($cmd === 'window.open')
            $open[$args['label']] = $args;
        if ($cmd === 'window.close')
            unset($open[$args['label']]);
        return null;
    };
    try
    {
        $desk = new Desk($db, $board, false);
        $desk->SetScreen(['x' => 0, 'y' => 0, 'width' => 1000, 'height' => 600]);
        rejected(fn() => $desk->SetScreen(['x' => 0, 'y' => 0, 'width' => 'wide', 'height' => 600]), 'screen');
        $r = $apps->Hello(['app' => 'com.example.clocks', 'name' => 'Clocks', 'widgets' => [['name' => 'a', 'sizes' => ['1x1', '2x1']], ['name' => 'b', 'sizes' => ['2x2']]]], null);
        $apps->SetStatus($r['app']['id'], 'allowed');
        $ids = array_map(fn($w) => $board->Add($w['id']), $board->Available());
        same([170, 170], $desk->Pixels('1x1'));
        same([352, 170], $desk->Pixels('2x1'));
        $desk->Sync();
        same(['w-' . $ids[0], 'w-' . $ids[1]], array_keys($open));
        $a = $open['w-' . $ids[0]];
        $b = $open['w-' . $ids[1]];
        same([true, false, "/w/{$ids[0]}", 170, 170, 1000 - Desk::MARGIN - 170, Desk::MARGIN], [$a['desktop'], $a['transparent'], $a['url'], $a['width'], $a['height'], $a['x'], $a['y']]);
        ok($b['y'] >= $a['y'] + 170 + Desk::GAP || $b['x'] + $b['width'] + Desk::GAP <= $a['x'], 'the second doesn\'t overlap the first');
        same(352, $b['width']);
        // A second sync opens nothing twice; where the person drags one is kept.
        $calls = [];
        $desk->Sync();
        same(['window.list'], array_column($calls, 0));
        $desk->Move($ids[0], 10, 20);
        same(['x' => 10, 'y' => 20], $db->One('SELECT x, y FROM placements WHERE id = ?', [$ids[0]]));
        rejected(fn() => $desk->Move($ids[0], 999999, 0), 'too far');
        // Another size: its window follows.
        $board->Resize($ids[0], '2x1');
        $calls = [];
        $desk->Fit($ids[0]);
        same([['window.setSize', ['label' => 'w-' . $ids[0], 'width' => 352, 'height' => 170]]], $calls);
        // Lost off the screen: back to a free spot.
        $calls = [];
        $desk->Replace($ids[0]);
        same('window.move', $calls[0][0]);
        ok($calls[0][1]['x'] > 10, 'back on the right-hand side');
        // Off the board, or its app blocked: its window closes; allowed again: it opens where it was.
        $board->Remove($ids[1]);
        $desk->Sync();
        same(['w-' . $ids[0]], array_keys($open));
        $apps->SetStatus($r['app']['id'], 'blocked');
        $desk->Sync();
        same([], array_keys($open));
        $apps->SetStatus($r['app']['id'], 'allowed');
        $desk->Sync();
        same(['w-' . $ids[0]], array_keys($open));
        // Outside phpxe-desktop (no windows to call) it does nothing and never throws.
        Desk::$windows = fn() => throw new \RuntimeException('no control socket');
        $desk->Sync();
        $desk->Fit($ids[0]);
    }
    finally
    {
        Desk::$windows = null;
    }
});

test('http: the router, the window\'s door and the client', function () {
    global $tmp;
    $port = 18000 + getmypid() % 1000;
    installed("$tmp/http-apps", 'com.example.found', 'Found', [['name' => 'note', 'kind' => 'html']]);
    $env = ['XEWIDGET_DATA' => "$tmp/http", 'XEWIDGET_APPS' => "$tmp/http-apps", 'XEWIDGET_OPEN_API' => '1', 'PATH' => getenv('PATH'), 'PHP_CLI_SERVER_WORKERS' => '2'];
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname(__DIR__), $env);
    try
    {
        $base = "http://127.0.0.1:$port";
        $call = function (string $method, string $path, ?array $body = null, array $headers = []) use ($base) {
            $ctx = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 5,
                'header' => implode("\r\n", array_merge(['Content-Type: application/json'], $headers)), 'content' => $body === null ? '' : json_encode($body)]]);
            $text = @file_get_contents($base . $path, false, $ctx);
            preg_match('#\s(\d{3})\s#', $http_response_header[0] ?? '', $m);
            return [(int)($m[1] ?? 0), json_decode((string)$text, true)];
        };
        for ($i = 0; $i < 50 && @file_get_contents("$base/api/settings") === false; $i++)
            usleep(100_000);

        // The client finds xe-widget through an advert like phpxe-desktop's.
        $run = "$tmp/run";
        @mkdir("$run/phpxe-desktop/services", 0700, true);
        file_put_contents("$run/phpxe-desktop/services/" . XeWidget::ID . '.json', json_encode([
            'id' => XeWidget::ID, 'name' => 'xe-widget', 'url' => $base, 'secret' => 'test', 'paths' => ['/v1/'], 'pid' => getmypid()]));
        putenv("XDG_RUNTIME_DIR=$run");
        $client = XeWidget::Connect('com.example.clocks', 'Clocks', CLOCKS, "$tmp/clocks.key");
        ok($client !== null, 'connected');
        same('pending', $client->Status());
        same(51, strlen(trim(file_get_contents("$tmp/clocks.key"))), 'the key is kept (xw_ + 48 hex)');
        same('0600', substr(sprintf('%o', fileperms("$tmp/clocks.key")), -4));
        $client->Html('home', '<b>9:41</b>');
        Clock::$now = null;
        try
        {
            $client->Html('home', '<meta http-equiv="refresh" content="0">');
            throw new \LogicException('accepted');
        }
        catch (XeWidgetError $e)
        {
            ok(in_array($e->type, ['bad_request', 'too_often'], true), $e->type);
        }
        $client->Slides('tips', [['title' => 'Hello', 'image' => PIXEL]], 6);
        same([], $client->Placed());

        // The window's door: POSTs need its header, and /v1 never answers the window's routes.
        [$status] = $call('POST', '/api/settings', ['columns' => 5]);
        same(403, $status, 'a POST without X-Xe-Widget');
        [$status, $apps] = $call('GET', '/api/apps');
        same(200, $status);
        $app = $apps['apps'][0];
        same([['Found', false]], array_map(fn($a) => [$a['name'], $a['ran']], array_slice($apps['apps'], 1)), 'an installed app offering widgets is found before it runs');
        same(['Clocks', 'pending', false], [$app['name'], $app['status'], $app['installed']]);
        [$status] = $call('POST', "/api/apps/{$app['id']}/status", ['status' => 'allowed'], ['X-Xe-Widget: 1']);
        same(200, $status);
        [, $board] = $call('GET', '/api/board');
        same(2, count($board['available']));
        same(Board::FRAME_POLICY, $board['frame_policy']);
        foreach ($board['available'] as $w)
            same(200, $call('POST', '/api/board/add', ['widget' => $w['id']], ['X-Xe-Widget: 1'])[0]);
        [, $board] = $call('GET', '/api/board');
        same(['html', 'slides'], array_map(fn($p) => $p['widget']['kind'], $board['board']));
        same('<b>9:41</b>', $board['board'][0]['content']['html']);
        same(6, $board['board'][1]['content']['interval']);
        same(['home' => '1x1', 'tips' => '2x1'], $client->Placed());
        [$status, $err] = $call('POST', '/v1/widgets/home', ['html' => 'x'], ['X-Xe-Widget-Key: xw_nope']);
        same([401, 'unknown_app'], [$status, $err['error']['type']]);
        [$status] = $call('POST', "/api/placements/{$board['board'][0]['id']}/open", [], ['X-Xe-Widget: 1']);
        same(422, $status, 'not installed here: it says so');
        [$status, $err] = $call('POST', "/api/placements/{$board['board'][0]['id']}/open", ['page' => '//evil.example/'], ['X-Xe-Widget: 1']);
        same([422, 'That isn\'t a page of the app.'], [$status, $err['error']], 'only a page of its own app');
        // Each widget's own window: its page, what it shows, where it's put.
        $pid = $board['board'][0]['id'];
        $page = @file_get_contents("$base/w/$pid");
        ok(str_contains((string)$page, 'js/widget.js'), 'the widget page');
        ok(str_contains(implode("\n", $http_response_header), "frame-src 'none'"), 'under the page policy');
        [$status, $one] = $call('GET', "/api/placements/$pid");
        same([200, '<b>9:41</b>', Board::FRAME_POLICY], [$status, $one['placement']['content']['html'], $one['frame_policy']]);
        same(404, $call('GET', '/api/placements/999')[0]);
        same(200, $call('POST', "/api/placements/$pid/move", ['x' => 40, 'y' => 60], ['X-Xe-Widget: 1'])[0]);
        same(422, $call('POST', "/api/placements/$pid/move", ['x' => 'left'], ['X-Xe-Widget: 1'])[0]);
        same(200, $call('POST', '/api/screen', ['x' => 0, 'y' => 0, 'width' => 1280, 'height' => 800], ['X-Xe-Widget: 1'])[0]);
        same(422, $call('POST', '/api/screen', ['x' => 0, 'y' => 0, 'width' => 10, 'height' => 800], ['X-Xe-Widget: 1'])[0]);
        same([200, ['ok' => true]], $call('GET', '/start'));
        same(404, $call('GET', '/w/abc')[0]);
        [$status, $page] = $call('GET', '/api/nothing');
        same(404, $status);
    }
    finally
    {
        proc_terminate($proc);
        proc_close($proc);
        putenv('XDG_RUNTIME_DIR');
    }
});

// endregion

echo "\n" . ($failed ? "FAILED: $failed of " . ($passed + $failed) : "OK ($passed tests)") . "\n";
exit($failed ? 1 : 0);
