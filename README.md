# xe-widget

Widgets on your desktop, offered by your apps: a clock, the projects you haven't pushed, a slideshow of what to watch
next. Each sits on the desktop like an OS widget: a small window of its own, under your other windows, on every
workspace, out of the taskbar. Apps decide what a widget **shows**; you decide **which** widgets are on the desktop,
**where** and **how big**. xe-widget keeps the rules.

- **Apps offer, you place.** xe-widget finds the installed apps that offer widgets by itself, without starting them,
  and an app also offers its widgets when it runs. Nothing shows until you allow the app (under **Apps**); then
  **＋ Add a widget** puts one on the desktop, at a free spot down the right-hand side. Point at a widget and a handle shows at its top: drag it by the grip (or its name) to put it anywhere, and its
  **⋯** menu picks a size from the ones the widget comes in, slows down or pauses a slideshow, opens its app or
  xe-widget, or takes it off. It stays where you left it, start after start. xe-widget's own window shows them all at
  once (**Arrange** does the same there, and **⌖** brings back one lost off the screen). Block an app and its widgets
  disappear; allow it again and they're back where they were. A widget whose app hasn't run yet waits with a
  **Start** button; the app fills it in once it runs.
- **A widget is a drawing, nothing more.** It can't go online, read your files, reach the app that sent it, other
  apps or xe-widget itself. The one thing it may do is ask to **open its own app** (a click on it).
- **Yours to start.** xe-widget comes with phpxe-desktop as a core app, but it starts at sign-in only if you tick
  that in its **Settings**; started at sign-in, it opens only the widgets. It lives in the tray: closing its window
  keeps the widgets on the desktop (and apps keep sending), Quit from the tray takes them away. Where the desktop has
  no tray, the window stays open, minimised.
- **On X11 (and XWayland).** Wayland doesn't let an app place its windows or keep them under others, so xe-widget
  asks for X11 (`window.backend`); GNOME and KDE on Wayland run it through XWayland.

![Two widgets on the desktop: a clock at the bottom left, a slideshow on the right](docs/screenshots/desktop.png)

xe-widget's own window shows everything on the desktop at once:

![The board: a slideshow from xe-tube, two clocks and xe-deploy's list of projects to push](docs/screenshots/board.png)

| | |
|---|---|
| ![Arranging: sizes, slideshow speed, take off, drag to move](docs/screenshots/arrange.png) | ![Apps wait until you allow them](docs/screenshots/apps.png) |
| ![In the dark](docs/screenshots/board-dark.png) | ![Add a widget](docs/screenshots/add.png) |

It's a [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) app (PHP 8.2, SQLite, a plain-JS page).

## Apps with widgets

| App | Widget | What it shows |
|-----|--------|---------------|
| [xe-deploy](https://github.com/acidtumbleweed/xe-deploy) | **To push** (html) | projects with commits not on their remote, a branch with no upstream, or uncommitted changes |
| [xe-tube](https://github.com/acidtumbleweed/xe-tube) | **For you** (slides) | a slideshow of videos it picked for you, with their pictures (never anything adult) |

Each lists its widgets in its `phpxe-desktop.json` (so xe-widget finds them once it's installed), copies
`client/XeWidget.php` into its own `lib/` and sends when what it shows changes, while it runs.

## The rules

What xe-widget enforces, whatever an app sends:

| | |
|---|---|
| Where | Each widget is a window on the desktop, sized in square cells (100 to 320 pixels; Settings) with 12 pixels between cells: a 2 × 1 widget at 170 pixels is 352 × 170. A new one goes to the first free spot down the right-hand side of the screen; after that it's where you drag it. Only you move, resize, add and remove them. Without phpxe-desktop (`php -S`), xe-widget's own window is a board: a grid of 2 to 8 columns, packed in the order you give. |
| Sizes | `1x1 2x1 1x2 2x2 3x1 3x2 4x1 4x2 4x3` (columns × rows). A widget comes in the sizes its app lists; you pick among them. |
| How many | Up to 20 widgets per app, 40 on the board. |
| What it sends | An html widget up to 256 KB (its CSS up to 64 KB); a slideshow up to 20 slides, each picture a PNG, JPEG, GIF or WebP inside it (a `data:` URL) of up to 192 KB. No `<meta http-equiv>` and no `<base>`. |
| How often | A widget's content changes at most every 2 seconds. A widget xe-widget reads from its app (below) is read at most every 30 seconds, and only while it's on the board and the app is running. |
| What it can do | An html widget runs in a frame with `sandbox="allow-scripts"` and no same-origin, under its own policy: `default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; font-src data:; media-src data:; form-action 'none'`. So its own script runs on what it was sent, and nothing loads from anywhere. The board's page adds `frame-src 'none'`: following a link or setting `location` goes nowhere (a widget that keeps trying is stopped until its app sends something new). No forms, pop-ups or downloads. |
| Opening its app | A click on an element marked `data-open`, or `xeWidget.open()` from its script, asks the board to open **that widget's own app**: its installed file (as xe-market finds it), started on its own; a running app just shows its window. It may name **a page of that app** to open at (`data-open="/#/watch/5"`, `xeWidget.open('/notes?id=3')`, a slide's `"open": "/…"`): a path only, never another host (no `//` at the start), no spaces, backslashes or control characters, up to 500 bytes. The app gets it as phpxe-desktop's `--phpxe-page` (apps built with phpxe-desktop 0.5.12 or newer go there, a running one moves its window; older ones just open). Nothing else, never a file, an address or a command from the widget. |
| Slideshows | xe-widget draws them (title, text, picture) and turns them over at the speed the app suggests (3 to 300 seconds), or at yours; hovering holds the slide; you can pause them. A slide opens the app when clicked unless the app says not to. |

## For app makers

xe-widget offers `/v1/` through phpxe-desktop's **local API**: a running xe-widget advertises its address and a secret
for this run in `$XDG_RUNTIME_DIR/phpxe-desktop/services/com.acidtumbleweed.xewidget.json` (readable only by your
user). Every request carries `X-Phpxe-Secret` (the advert's secret) and, after the hello, `X-Xe-Widget-Key` (your
app's own key). Requests with an `Origin` header (web pages) are refused. Say hello with your app's phpxe-desktop
`id`: it's how xe-widget finds your app to open it.

**Be found before you run.** List the same widgets under `offers` in your `phpxe-desktop.json` (phpxe-desktop 0.5.12
or newer). Installing copies them into your app's `installed.json`, and xe-widget reads them from there whenever its window
loads, so the person can allow your app and place its widgets without starting it:

```json
"offers": {
    "com.acidtumbleweed.xewidget": {
        "description": "World clocks for your desktop.",
        "widgets": [{"name": "home", "label": "Clock: home", "kind": "html", "sizes": ["1x1", "2x1"]}]
    }
}
```

Same fields as the hello, checked the same way. The list is read again when the installed version changes (an install
or an update): for an app that hasn't run yet it's the whole list; once your app has said hello, what it says at run
time wins (the installed list only adds and updates). A placed widget shows "fills this in when it runs" with a button
that starts your app, until you send its content. Your first hello gets a key and keeps whatever the person chose:
allowing a found app trusts the first program that says hello with its id, and after that the usual rule holds (a hello
without that key waits for the person again). Keep the two lists the same; a test that compares them is cheap.

From PHP, copy [`client/XeWidget.php`](client/XeWidget.php) into your app:

```php
use XeWidget\Client\XeWidget;
use XeWidget\Client\XeWidgetError;

$board = XeWidget::Connect('com.example.clocks', 'World Clocks', [
    ['name' => 'home', 'label' => 'Clock: home', 'kind' => 'html', 'sizes' => ['1x1', '2x1']],
    ['name' => 'tips', 'label' => 'Tips', 'kind' => 'slides', 'sizes' => ['2x1', '2x2']],
], Desktop::DataDir() . '/xe-widget.key');

if ($board !== null) {   // null: xe-widget isn't running, nothing to do
    try {
        $board->Html('home',
            '<div class="c" data-open><b id="t"></b></div>
             <script>setInterval(() => t.textContent = new Date().toLocaleTimeString(), 1000)</script>',
            '.c { height: 100%; display: grid; place-items: center; font-size: 40px; color: var(--xw-text) }');
        $board->Slides('tips', [
            ['title' => 'Did you know?', 'text' => 'Ctrl+K finds anything.', 'image' => '/path/tip.jpg'],
        ], 8);
        $placed = $board->Placed();   // ['home' => '1x1', …]: only keep those up to date
    } catch (XeWidgetError $e) {
        // $e->type: blocked | not_found | bad_request | too_large | too_often | unavailable
    }
}
```

A widget's frame gets the board's colours as CSS variables: `--xw-text`, `--xw-muted`, `--xw-accent`, `--xw-bg`,
`--xw-line` (they follow light and dark), and a transparent page on the board's tile. Send fonts and pictures inside
the content as `data:` URLs.

Your app's PHP only runs while it's open. To keep a widget current while it's closed, either send it whenever you
have something new (on start, after a change), or, for a background app (manifest `background`, `localApi`), let
xe-widget read it: give the widget a `source` (a path under your `localApi`, answering the same JSON as you'd send)
and a `refresh` (seconds).

### The API

| | |
|---|---|
| `POST /v1/hello` | `{app, name, description?, widgets: [{name, label?, description?, kind: "html" \| "slides", sizes?, source?, refresh?}]}` → `{status, widgets, key?}`. Say it at every start: it keeps your widgets current (one you no longer list leaves the board; a placement at a size you dropped moves to your first). `key` comes only when one is issued: keep it. Without your key (lost, or someone else using your id) a new key is issued and the app waits for the person again. |
| `GET /v1/status` | `{status, widgets: [{name, kind, placed, size, updated}], limits}`: which of your widgets are on the board, at what size. |
| `POST /v1/widgets/{name}` | html: `{html, css?}`; slides: `{slides: [{title?, text?, image?, open?}], interval?}` (`open`: true (the default), false, or a page of your app such as `"/#/watch/5"`) → `{ok, status, widget}`. A pending app may send: it shows once the person allows it. |

Errors are `{error: {type, message}}` with a status: `unknown_app` 401, `blocked` 403, `not_found` 404,
`too_large` 413, `bad_request` 422, `too_often` 429.

## Working on it

```bash
composer install
composer build                      # pages/ + components/ → build/
composer test                       # tests/run.php: apps, found apps, the rules, the board, reading widgets, the router + client
XEWIDGET_DATA=/tmp/xw XEWIDGET_OPEN_API=1 PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8193 -t public
phpxe-desktop run .                 # as the desktop app
```

`XEWIDGET_OPEN_API=1` lets `/v1/` through without the local API's secret, and `XEWIDGET_APPS=<folder>` makes it look for
installed apps (`<folder>/<id>/installed.json`) only there (both only outside phpxe-desktop). An app run in a
browser finds this xe-widget through an advert you write yourself: a
`phpxe-desktop/services/com.acidtumbleweed.xewidget.json` (`id`, `url` http://127.0.0.1:8193, any `secret`, `paths`
`["/v1/"]`, the server's `pid`) under the `XDG_RUNTIME_DIR` you give the app.

Releases: push a tag `v<version>` (the same as `phpxe-desktop.json`'s version); GitHub Actions builds and signs the
file (`.github/workflows/release.yml`, `bin/release.sh`).

## Where things are

| Path | |
|---|---|
| `public/index.php` | The front controller: `/v1` for apps, `/api` for the window, the page. |
| `src/Apps.php` | Apps, their keys and status. |
| `src/Widgets.php` | What apps declare, the content rules, pushing and reading widgets. |
| `src/Board.php` | Placements, order, sizes, slideshow speed, the grid's settings, the frame policy. |
| `src/Desk.php` | The desktop: a window per widget (`Sync`), sizes in pixels, free spots, where they were dragged. |
| `src/Scan.php` | Finding installed apps that offer widgets (their installed.json's `offers`), without starting them. |
| `src/Launcher.php` | Opening a widget's app from its install record; where install records are. |
| `src/Db.php`, `src/Clock.php`, `src/ApiError.php` | SQLite (`widget.sqlite` in the data folder), the time, errors for apps. |
| `pages/`, `components/`, `public/js/board.js`, `public/app.css` | xe-widget's window (`index`) and each widget's (`widget`, `public/js/widget.js`); `public/js/tile.js` draws a widget for both. |
| `client/XeWidget.php` | The client for PHP apps. |
