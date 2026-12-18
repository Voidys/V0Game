<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Splits the shared admin rights: Comments (now "Player reports"), Analytics and Config Planets used to be gated on the
 * multi-IP right (ShowMultiIPPage), Chat and Abuse reviews on the abuse report right (ShowAbuseReportPage). Every page now
 * has a right of its own, so staff that holds an old right gets the new page rights it used to imply (nobody loses access).
 *
 * Idempotent (a right that is already 1 stays as it is). Self-contained CLI script, like the other PHP migrations (the
 * upgrader copies it to the project root; `php install/migrations/migration_1796700100.php` works too).
 */

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__, 2);

require_once $root . '/vendor/autoload.php';

(new Symfony\Component\Dotenv\Dotenv())->bootEnv($root . '/.env');

$database = (new App\Game\Core\DatabaseConfig($root, $_SERVER['DATABASE_URL'] ?? null, $_SERVER['TABLE_PREFIX'] ?? null))->get();

/** old right => new rights it implied */
$implied = [
    'ShowMultiIPPage'     => ['ShowCommentsPage', 'ShowAnalyticsPage', 'ShowConfigPlanetsPage'],
    'ShowAbuseReportPage' => ['ShowChatPage', 'ShowAbuseReviewsPage'],
];

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $database['host'], $database['port'] ?? '3306', $database['databasename']),
        $database['user'],
        $database['userpw'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
    );
    $table = '`' . str_replace('`', '', $database['tableprefix']) . 'users`';

    $update = $pdo->prepare("UPDATE $table SET `rights` = :rights WHERE `id` = :id");
    $changed = 0;
    foreach ($pdo->query("SELECT `id`, `rights` FROM $table WHERE `rights` IS NOT NULL AND `rights` <> ''")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        try {
            $rights = App\Game\Core\StoredData::decode($row['rights']);
        } catch (Throwable) {
            continue; // unreadable row: leave it alone
        }
        $new = $rights;
        foreach ($implied as $old => $grants) {
            if (($rights[$old] ?? 0) == 1) {
                foreach ($grants as $grant) {
                    $new[$grant] = 1;
                }
            }
        }
        if ($new !== $rights) {
            $update->execute([
                ':rights' => App\Game\Core\StoredData::encode($new),
                ':id'     => $row['id'],
            ]);
            $changed++;
        }
    }
    echo sprintf('%d staff accounts got the split page rights', $changed), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
