<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

use App\Kernel;

// An update uploaded before the hosting's PHP version was switched: explain it instead of Composer's bare platform
// error. Plain PHP that old versions can parse; keep it in step with "php" in composer.json.
if (PHP_VERSION_ID < 80500) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    header('Retry-After: 3600');
    header('Cache-Control: no-store');
    $running = htmlspecialchars(PHP_VERSION, ENT_QUOTES);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>PHP 8.5 needed</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem}'
        . 'code{background:#8883;padding:0 .25em}</style></head><body>'
        . '<h1>This game needs PHP 8.5</h1>'
        . '<p>The server runs PHP <code>' . $running . '</code>, but V0Game now needs <strong>PHP 8.5 or newer</strong>. Switch the PHP '
        . 'version of this site to 8.5 in the hosting panel (the cron job too), then reload this page: the files are already up to '
        . 'date and the database is updated on the first visit.</p>'
        . '<h2 lang="de">Dieses Spiel braucht PHP 8.5</h2>'
        . '<p lang="de">Der Server läuft mit PHP <code>' . $running . '</code>, V0Game braucht jetzt <strong>PHP 8.5 oder neuer</strong>. '
        . 'Stelle die PHP-Version dieser Seite im Hosting-Panel auf 8.5 um (auch für den Cronjob) und lade die Seite neu: Die Dateien '
        . 'sind schon aktuell, die Datenbank wird beim ersten Aufruf aktualisiert.</p>'
        . '</body></html>';

    return;
}

require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';

return static function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
