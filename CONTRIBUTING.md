# Contributing: a code tour

A map of the code base for people who fork V0Game or start working on it.

Author: Abraxis <dev@voidverse.net> · [www.voidverse.net](https://www.voidverse.net)

## Where things live

| Folder | What is in it |
|---|---|
| `public/index.php` | The only PHP entry point. Every request goes through Symfony. |
| `src/Controller/{Login,Game,Account,Admin}/` | One controller per page. Each action has a `#[GameRoute]` attribute with its URL. |
| `src/Game/` | The game itself: rules, fleets, battles, buildings, cron jobs. Namespace `App\Game\*`. |
| `src/Game/Core/` | Shared game logic: database, config, resources, build queues, fleet launching. |
| `src/Game/Missions/` | One `MissionCase*` class per fleet mission (attack, transport, expedition, ...). |
| `src/Game/BattleEngine/` | Combat: Rust engine (`bin/battlerust`) with a PHP fallback that gives identical results. |
| `src/Game/Cronjob/` | Periodic tasks run by `bin/console app:cron:run` (every minute). |
| `src/Game/Support/` | Constants, table names and small stateless helper functions. |
| `templates/<area>/` | Twig templates, one per page. |
| `translations/` | Texts, one YAML file per domain and language (`ingame.en.yaml`, `ingame.de.yaml`, ...). |
| `public/scripts/`, `public/styles/` | JavaScript (native ES modules) and CSS (cascade layers, themes are token sets). |
| `install/migrations/` | Database changes. Every schema change is a new migration file. |
| `tests/Unit`, `tests/Integration` | PHPUnit tests. Integration tests use the `db_test` database. |

## How a request flows

1. `public/index.php` boots Symfony.
2. The router finds the controller action by its `#[GameRoute(area, path, page, mode)]` attribute.
3. `GameControllerListener` boots the game for that area (session, user, current planet, config).
4. The action reads input with `$this->input()->int('id')` / `->string('name')` (already HTML-encoded) and returns
   a Response: `render()`, `messageResponse()`, `redirectToRoute()` or `jsonResponse()`.
5. Templates are Twig with autoescaping on. Texts come from `LNG.key`.

Never read superglobals or call `header()`/`setcookie()` in game code: request data comes from the game state and
`$this->input()`, responses are Symfony Response objects.

## Front end: Turbo Drive

Links and forms do not reload the page: [Turbo Drive](https://turbo.hotwired.dev/) (`public/scripts/lib/turbo.js`)
fetches the next page and swaps the `<body>`. Moving to another area (game, account, admin, public pages) still
reloads, because each area marks its own CSS and entry script with `data-turbo-track="reload"`.

- An ES module runs only **once** per tab, but pages come and go. Put code that touches the page into an init:
  `onPage(import.meta.url, (body) => { ... })` in page modules, `onRender(...)` for app-wide widgets (both from
  `public/scripts/app/page.js`). An init may return a cleanup (stop timers, observers, window listeners).
- Delegated listeners on `document` (`registerActions()`, `on(document, ...)`) stay at module level.
- Navigate from scripts with `visit(url)` / `reload()`, not `location.href`.
- Links or forms that must load normally (downloads, exports) get `data-turbo="false"`.
- A form POST answered with a normal page gets status 422 for Turbo (`TurboFormResponseListener`), so Turbo shows it;
  redirects after POST work as before.
- Per-request JSON data (`data_island()`) belongs in the body: Turbo replaces the body and only merges the head.

## How a fleet works

1. The fleet pages (`FleetStep1/2/3Controller`) collect ships, target and mission.
2. `FleetLauncher` checks the rules and writes the fleet row.
3. The cron job and page loads run `FlyingFleetHandler`, which calls the mission class when a fleet arrives
   (`TargetEvent()`), when it finishes holding (`EndStayEvent()`) and when it comes back (`ReturnEvent()`).
4. Attacks build the battle in `BattleSetup`, run it in the battle engine and write the report in `BattleReporting`.

## Reading the code

- **Methods are short.** No method in `src/` is longer than 50 lines (CI: `tools/ci/long-methods-check.php`).
  A long action reads like a table of contents: the top-level method calls private helpers named after each step
  (`loadTargetPlanet()`, `buildShipRows()`, `applyResourceLoss()`). Start at the public method and go down.
- **Every complex function has a docblock** (CI: `tools/ci/docblock-check.php`).
- **Dependencies are injected.** Game classes get `Database`, `ConfigRegistry` and `Singleton` in their constructor.
  Shared game services (player rules, fleet math, build costs) come through the `GameUtilities` trait:
  `$this->protectionRules()`, `$this->fleetFunctions()`, `$this->buildFunctions()`, ...
- **Some old globals remain** (`$LNG`, `$resource`, `$reslist`, `$pricelist`). They hold language texts and the
  game data tables (element IDs, names, costs).
- **Enums** for game constants are in `src/Game/Enum/` (`Mission`, `MessageType`, `PlanetType`, ...).

## Making a change

1. Find the page: the URL path is in a `#[GameRoute]` attribute (`grep -rn "'game', 'fleet" src/Controller`).
2. Keep game mechanics in `src/Game/`, page logic in the controller, markup in the template.
3. New texts: add the key to every locale you touch, at least `de` and `en`.
4. New database columns or tables: add a migration in `install/migrations/`.
5. Commit messages are lower case. Keep diffs small and in the existing style.
6. Before you push, run:

```sh
ddev exec vendor/bin/phpunit
ddev exec vendor/bin/php-cs-fixer fix
ddev exec bin/console lint:twig templates
php tools/ci/long-methods-check.php src
php tools/ci/docblock-check.php src
```

