<?php

/*
 * xe-widget's front controller.
 *
 * For apps (phpxe-desktop's local API: only programs of this OS user that read the advert's secret get here):
 *   POST /v1/hello            {app, name, description?, widgets: [{name, label?, description?, kind, sizes, source?, refresh?}]}
 *   GET  /v1/status           whether the person allowed the app, and which of its widgets are on the board, at what size
 *   POST /v1/widgets/{name}   the widget's content: {html, css?} or {slides: [{title, text, image, open}], interval?}
 *   Apps send their key in X-Xe-Widget-Key (from their hello). Answers are JSON; errors {error: {type, message}}.
 *
 * For the windows:
 *   GET  /                       the manager: what's on the desktop, the apps, the settings (drawn by js/board.js)
 *   GET  /w/{id}                 one widget, in its own window on the desktop (js/widget.js)
 *   GET  /start                  phpxe-desktop's background.onStart: opens every widget's window (Desk::Sync)
 *   GET  /api/board, /api/apps, /api/settings, /api/placements/{id}   (/start, /api/board and /api/apps also look for
 *        apps on this computer that offer widgets in their installed.json: Scan)
 *   POST /api/board/add {widget, size?}, /api/board/order {ids}, /api/placements/{id}/remove|size|slides|open {page?}|move|place,
 *        /api/apps/{id}/status|delete, /api/settings {columns?, cell?, autostart?}, /api/screen {x, y, width, height}
 *   POSTs need header X-Xe-Widget: 1 and a local Host.
 *
 * Outside phpxe-desktop (php -S, for working on the page), XEWIDGET_DATA picks the data folder, XEWIDGET_OPEN_API=1
 * lets /v1 through without the local API's secret and XEWIDGET_APPS is the one folder of installed apps to look in.
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use Phpxe\Desktop\LocalApi;
use XeWidget\ApiError;
use XeWidget\Apps;
use XeWidget\Board;
use XeWidget\Db;
use XeWidget\Desk;
use XeWidget\Launcher;
use XeWidget\Scan;
use XeWidget\Widgets;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XEWIDGET_DATA') ?: __DIR__ . '/../storage/data');
@mkdir($dataDir, 0700, true);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function body(int $max): array
{
    $text = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($text) > $max)
        json_out(['error' => ['type' => 'too_large', 'message' => 'The request is too big.']], 413);
    $data = json_decode($text, true);
    return is_array($data) ? $data : [];
}

// Working on it outside phpxe-desktop: XEWIDGET_APPS = the only folder of installed apps to look in (tests).
if (!$desktop && ($appsDir = getenv('XEWIDGET_APPS')))
{
    Launcher::$userDir = $appsDir;
    Launcher::$systemDir = '';
}

$db = new Db("$dataDir/widget.sqlite");
$widgets = new Widgets($db);
$apps = new Apps($db, $widgets);
$board = new Board($db);
$desk = new Desk($db, $board, $desktop);
$scan = new Scan($apps);

/** The tray's tooltip (how many widgets are on the board) and whether it asks for attention (an app waiting). */
$tray = function () use ($desktop, $apps, $board) {
    if (!$desktop)
        return;
    $n = $board->Count();
    $waiting = $apps->Waiting();
    $tip = 'xe-widget · ' . ($n === 1 ? '1 widget' : "$n widgets") . ($waiting ? " · $waiting waiting" : '');
    try { Desktop::SetTray($tip, $waiting > 0); } catch (\Throwable) { }
};

// region /v1: apps

if (str_starts_with($path, '/v1/'))
{
    if (!LocalApi::IsLocalCall() && ($desktop || getenv('XEWIDGET_OPEN_API') !== '1'))
        json_out(['error' => ['type' => 'not_local', 'message' => 'Apps reach xe-widget through its local API (see its README).']], 403);
    $key = $_SERVER['HTTP_X_XE_WIDGET_KEY'] ?? null;
    $key = is_string($key) ? $key : null;
    try
    {
        if ($method === 'POST' && $path === '/v1/hello')
        {
            $r = $apps->Hello(body(200_000), $key);
            if ($r['new'] && $desktop)
            {
                try { Desktop::Notify("{$r['app']['name']} offers widgets", 'Open xe-widget to allow it, then put its widgets on your board.'); } catch (\Throwable) { }
                $tray();
            }
            json_out(['status' => $r['app']['status'], 'widgets' => $widgets->StatusFor($r['app']['id'])] + ($r['key'] !== null ? ['key' => $r['key']] : []));
        }
        $app = $apps->ByKey($key) ?? throw new ApiError('unknown_app', 'Say hello first (POST /v1/hello) and send the key you got in X-Xe-Widget-Key.', 401);
        $apps->Seen($app['id']);
        if ($app['status'] === 'blocked')
            throw new ApiError('blocked', 'The person blocked this app in xe-widget.', 403);
        if ($method === 'GET' && $path === '/v1/status')
            json_out(['status' => $app['status'], 'widgets' => $widgets->StatusFor($app['id']), 'limits' => [
                'sizes' => Widgets::SIZES, 'max_content' => Widgets::MAX_CONTENT, 'max_image' => Widgets::MAX_IMAGE,
                'max_slides' => Widgets::MAX_SLIDES, 'min_push' => Widgets::MIN_PUSH, 'frame_policy' => Board::FRAME_POLICY,
            ]]);
        if ($method === 'POST' && preg_match('~^/v1/widgets/([A-Za-z0-9][A-Za-z0-9_-]{0,39})$~', $path, $m))
            json_out(['ok' => true, 'status' => $app['status'], 'widget' => $widgets->Push($app, $m[1], body(4_500_000))]);
        throw new ApiError('not_found', "There's no $method $path.", 404);
    }
    catch (ApiError $e)
    {
        json_out(['error' => ['type' => $e->type, 'message' => $e->getMessage()]], $e->status);
    }
}

// endregion

// region /api: the window

$routeId = fn(string $pattern) => preg_match($pattern, $path, $m) ? (int)$m[1] : null;

if ($method === 'GET')
{
    switch (true)
    {
        case $path === '/start':
            // The launcher asks for this once it's up (manifest background.onStart), with or without a window.
            $scan->Run();
            $widgets->PullDue();
            $desk->Sync();
            $tray();
            json_out(['ok' => true]);
        case $path === '/api/board':
            $scan->Run();
            $widgets->PullDue();
            $desk->Sync();
            $tray();
            json_out([
                'desktop' => $desktop,
                'settings' => $board->Settings(),
                'board' => $board->View(),
                'available' => $board->Available(),
                'waiting' => $apps->Waiting(),
                'frame_policy' => Board::FRAME_POLICY,
                'limits' => ['sizes' => Widgets::SIZES, 'min_interval' => Widgets::MIN_INTERVAL, 'max_interval' => Widgets::MAX_INTERVAL, 'max_on_board' => Board::MAX_ON_BOARD],
            ]);
        case ($id = $routeId('~^/api/placements/(\d+)$~')) !== null:
            // One widget's window: what it shows, while its app is allowed (else it closes).
            $widgets->PullDue(1);
            foreach ($board->View() as $p)
                if ($p['id'] === $id)
                    json_out(['placement' => $p, 'settings' => $board->Settings(), 'frame_policy' => Board::FRAME_POLICY,
                        'limits' => ['min_interval' => Widgets::MIN_INTERVAL, 'max_interval' => Widgets::MAX_INTERVAL]]);
            json_out(['error' => 'That widget isn\'t on the desktop.'], 404);
        case $path === '/api/apps':
            // Apps found on this computer (their installed.json offers widgets) join the list before they ever run.
            $found = $scan->Run();
            $tray();
            json_out(['apps' => array_map(fn($a) => $a + ['installed' => Launcher::File($a['slug']) !== null], $apps->List()),
                'problems' => array_values($found['problems'])]);
        case $path === '/api/settings':
            $auto = null;
            if ($desktop)
                try { $auto = Desktop::Autostart(); } catch (\Throwable) { }
            json_out($board->Settings() + ['autostart' => $auto, 'desktop' => $desktop, 'data' => $dataDir,
                'ranges' => ['columns' => Board::COLUMNS, 'cell' => Board::CELL]]);
        case str_starts_with($path, '/api/'):
            json_out(['error' => 'No such thing.'], 404);
    }
    $page = $path === '/' ? 'index' : (preg_match('~^/w/\d+$~', $path) ? 'widget' : null);
    if ($page === null)
        json_out(['error' => 'No such thing.'], 404);
    if ($page === 'index')
        $tray();
    if (!is_file(dirname(__DIR__) . '/build/index.php'))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Cache-Control: no-store');
    // Frames on the board may never load an address (widgets are srcdoc drawings, which this doesn't cover): a widget
    // that sets location or follows a link goes nowhere. Widgets' frames inherit this; their own policy does the rest.
    header("Content-Security-Policy: frame-src 'none'; child-src 'none'; form-action 'none'; base-uri 'none'");
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context($page)->Execute();
    exit;
}

if ($method === 'POST' && str_starts_with($path, '/api/'))
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (($_SERVER['HTTP_X_XE_WIDGET'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        json_out(['error' => 'Not from xe-widget.'], 403);
    $b = body(100_000);
    try
    {
        switch (true)
        {
            case $path === '/api/board/add':
                $id = $board->Add((int)($b['widget'] ?? 0), isset($b['size']) && $b['size'] !== '' ? (string)$b['size'] : null);
                $desk->Sync();
                $tray();
                json_out(['ok' => true, 'id' => $id]);
            case $path === '/api/board/order':
                $board->Order(is_array($b['ids'] ?? null) ? $b['ids'] : []);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/placements/(\d+)/remove$~')) !== null:
                $board->Remove($id);
                $desk->Sync();
                $tray();
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/placements/(\d+)/size$~')) !== null:
                $board->Resize($id, (string)($b['size'] ?? ''));
                $desk->Fit($id);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/placements/(\d+)/move$~')) !== null:
                // Where the person dragged its window (the window says so after a move).
                if (!is_numeric($b['x'] ?? null) || !is_numeric($b['y'] ?? null))
                    throw new \InvalidArgumentException('Where to? {x, y}');
                $desk->Move($id, (int)$b['x'], (int)$b['y']);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/placements/(\d+)/place$~')) !== null:
                // Back to a free spot (a widget lost off the screen).
                $desk->Replace($id);
                json_out(['ok' => true]);
            case $path === '/api/screen':
                $desk->SetScreen($b);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/placements/(\d+)/slides$~')) !== null:
                $interval = isset($b['interval']) && $b['interval'] !== '' && $b['interval'] !== null ? (int)$b['interval'] : null;
                $board->SetSlides($id, $interval, array_key_exists('paused', $b) ? (bool)$b['paused'] : null);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/placements/(\d+)/open$~')) !== null:
                // A widget asked to open its app (a click inside it): only ever that widget's own app.
                $p = $board->Placement($id);
                if ($p['app_status'] !== 'allowed')
                    json_out(['error' => 'Its app isn\'t allowed.'], 403);
                // At a page of that app when the widget names one (a slide's "open", data-open="/…", xeWidget.open('/…')).
                $page = isset($b['page']) && $b['page'] !== '' ? (Widgets::Page($b['page']) ?? throw new \InvalidArgumentException('That isn\'t a page of the app.')) : null;
                Launcher::Open($p['app_slug'], $p['app_name'], $page);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/apps/(\d+)/status$~')) !== null:
                $apps->SetStatus($id, (string)($b['status'] ?? ''));
                $desk->Sync();
                $tray();
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/apps/(\d+)/delete$~')) !== null:
                $apps->Delete($id);
                $desk->Sync();
                $tray();
                json_out(['ok' => true]);
            case $path === '/api/settings':
                $board->SetSettings($b);
                if (isset($b['cell']))
                    $desk->FitAll();
                if (array_key_exists('autostart', $b) && $desktop)
                    Desktop::Autostart((bool)$b['autostart']);
                json_out(['ok' => true]);
        }
        json_out(['error' => 'No such thing.'], 404);
    }
    catch (\InvalidArgumentException|\RuntimeException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
}

json_out(['error' => 'No such thing.'], 404);

// endregion
