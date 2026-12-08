# xe-widget: notes for Claude

A phpxe-desktop app (README.md has what it does, the rules and the API): a board where the person places widgets
that apps of the same OS user offer. PHP 8.2+, phpxe templates (pages/, components/ → build/ by `composer build`), one
plain JS modules (public/js/board.js = the main window, widget.js = a widget's own window, tile.js = drawing for both), SQLite through the `sqlite3` extension (`Db`; the bundled static PHP has no
pdo_sqlite). No Composer packages beyond phpxe + phpxe-desktop. Core app: phpxe-desktop's install.sh installs it;
manifest `background.autostart` stays **false** (the person turns it on in Settings: `Desktop::Autostart`).

- **Two doors.** `/v1/*` = apps, only through phpxe-desktop's local API (manifest `localApi`; `LocalApi::IsLocalCall()`)
  + the app's own key (`X-Xe-Widget-Key`, sha256 in `apps.key_hash`). `/api/*` = the window: POSTs need
  `X-Xe-Widget: 1` and a local Host. Never let one reach the other. `XEWIDGET_OPEN_API` exists only outside
  phpxe-desktop.
- **Found apps** = `Scan` (run by /start, GET /api/board and GET /api/apps): installed.json files in `Launcher::Dirs()`
  (this user's, then /opt) whose `offers["com.acidtumbleweed.xewidget"].widgets` (phpxe-desktop's manifest `offers`) go
  through `Widgets::Declaration` and `Apps::Found`: new = pending with `key_hash` '' (never heard from); re-read only
  when the installed version changes (`found_version`), and for an app that has run (`ran`) only adding/updating
  (`Declare(..., false)`). Its first hello gets a key and keeps the status; after that, the usual key rule.
  Placed widgets without content show `waitingNote()` (tile.js) with a Start button (`Launcher::Open`).
- **Widgets live on the desktop**: each placement is its own phpxe-desktop window (`Desk::Sync`: `window.open` with
  `desktop`, `transparent` false (see-through windows draw black without a compositor), label `w-<id>`, page /w/{id} =
  pages/widget.html + public/js/widget.js; x/y in `placements`, free spot by `Desk::Place`, size = cells × `cell` + GAP).
  Sync runs at `/start` (manifest `background.onStart`), on GET /api/board and after every change that adds, removes or
  hides a widget; `Fit` after a size change. The handle drags with `phpxe.window.drag`, `window.moved` → POST move.
  Manifest `window.backend` x11 (Wayland can't place or keep windows below). Drawing is shared: public/js/tile.js.
  Tests replace the window calls with `Desk::$windows`. Without phpxe-desktop the main window's board is all there is.
- **Apps offer, the person places.** Only `/api` changes the board (`Board`: placements = order + a size from the
  widget's `sizes`; packed by the CSS grid, `grid-auto-flow: dense`); apps only declare widgets in their hello
  (`Widgets::Declaration`/`Declare`) and send content (`Widgets::Push`, or `PullDue` reads a `source` on the app's own
  local API while placed and the app runs). Pending/blocked apps' widgets never show (`Board::View` filters on
  `allowed`). A rule = a constant in `Widgets`/`Board` + its check + the README "The rules" table.
- **Widget content is untrusted.** html widgets: `Widgets::Content` refuses `<meta http-equiv>`/`<base>`; tile.js
  `frameDoc()` puts `Board::FRAME_POLICY` FIRST (a later policy can only tighten) and shows it in
  `<iframe sandbox="allow-scripts">` (never add allow-same-origin, allow-popups, allow-forms or allow-top-navigation);
  the page's own header `frame-src 'none'` stops frames navigating anywhere (srcdoc isn't covered by it), and a frame
  that loads again is reset, then stopped. Slides are drawn by tile.js with textContent; pictures only
  `data:image/(png|jpeg|gif|webp)`. Every app string in the window goes through `el()` (textContent), never innerHTML.
  The page itself has no script-src policy because srcdoc frames inherit it (their inline scripts must run).
- **Opening an app**: the one action a widget may ask for (`postMessage({xeWidget: 'open'})`, accepted only when
  `e.source` is that tile's frame; slides with `open`): POST /api/placements/{id}/open {page?} → `Launcher::Open` with the
  widget's app id from the database → its installed.json file (user dir, then /opt; console apps refused), started
  with `setsid -f` and the environment minus PHPXE_* and our bundled PHP's settings. The one thing content may add is
  a page of that same app (`Widgets::Page`: a path only, checked again by the launcher) → `--phpxe-page=<page>`. Never a
  file, URL or command from content.
- **Client** for PHP apps = `client/XeWidget.php` (one file apps copy; needs phpxe-desktop's `LocalApi`). Keep it in
  step with the API and the README table.
- Tests (must stay green): `composer test` (compiles pages/ first, then tests/run.php: temp databases, `Clock::$now`, `Widgets::$fetch`,
  `Launcher::$start/$userDir/$systemDir`, then the real router under `php -S` with the client through a written
  advert). Browser checks: README "Working on it" (no router script: `php -S … -t public`) + Playwright; check light
  and dark. The built app: `phpxe-desktop build . -o /tmp/x`, run with `--background` under xvfb-run + dbus-launch.
