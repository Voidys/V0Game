<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Pseudonymous IP matching: adds the hash columns (ip_hash, net_hash, ip_epoch, hosting) to `multi` and (user_ip_hash,
 * user_net_hash, user_ip_epoch, user_ip_hosting) to `users`, the pepper table `ip_pepper`, backfills the hashes from the
 * raw addresses that are still stored (first pepper = epoch 1, created here with random_bytes) and finally blanks
 * `multi.multi_ip`, which is no longer written. Raw users.user_lastip stays (90-day window, RetentionPolicy).
 *
 * Idempotent. Self-contained CLI script, like the other PHP migrations (the upgrader copies it to the project root;
 * `php install/migrations/migration_1796700900.php` works too).
 */

$root = is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ : dirname(__DIR__, 2);

require_once $root . '/vendor/autoload.php';

(new Symfony\Component\Dotenv\Dotenv())->bootEnv($root . '/.env');

$database = (new App\Game\Core\DatabaseConfig($root, $_SERVER['DATABASE_URL'] ?? null, $_SERVER['TABLE_PREFIX'] ?? null))->get();

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $database['host'], $database['port'] ?? '3306', $database['databasename']),
        $database['user'],
        $database['userpw'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
    );
    $prefix = str_replace('`', '', $database['tableprefix']);
    $multi = "`{$prefix}multi`";
    $pepperTable = "`{$prefix}ip_pepper`";

    $hasColumn = static function (string $table, string $column) use ($pdo, $prefix): bool {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
        $stmt->execute([':t' => $prefix . $table, ':c' => $column]);

        return $stmt->fetchColumn() !== false;
    };
    $hasIndex = static function (string $table, string $index) use ($pdo, $prefix): bool {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i');
        $stmt->execute([':t' => $prefix . $table, ':i' => $index]);

        return $stmt->fetchColumn() !== false;
    };

    $pdo->exec("CREATE TABLE IF NOT EXISTS $pepperTable (
        `epoch` int(11) unsigned NOT NULL,
        `pepper` char(64) NOT NULL,
        `created` int(11) unsigned NOT NULL,
        PRIMARY KEY (`epoch`)
    ) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    foreach ([
        ['multi', 'ip_hash', "char(32) NOT NULL DEFAULT '' AFTER `multi_ip`"],
        ['multi', 'net_hash', "char(32) NOT NULL DEFAULT '' AFTER `ip_hash`"],
        ['multi', 'ip_epoch', 'int(11) unsigned NOT NULL DEFAULT 0 AFTER `net_hash`'],
        ['multi', 'hosting', 'tinyint(1) NOT NULL DEFAULT 0 AFTER `ip_epoch`'],
        ['users', 'user_ip_hash', "char(32) NOT NULL DEFAULT '' AFTER `user_lastip`"],
        ['users', 'user_net_hash', "char(32) NOT NULL DEFAULT '' AFTER `user_ip_hash`"],
        ['users', 'user_ip_epoch', 'int(11) unsigned NOT NULL DEFAULT 0 AFTER `user_net_hash`'],
        ['users', 'user_ip_hosting', 'tinyint(1) NOT NULL DEFAULT 0 AFTER `user_ip_epoch`'],
    ] as [$table, $column, $definition]) {
        if (!$hasColumn($table, $column)) {
            $pdo->exec("ALTER TABLE `{$prefix}{$table}` ADD COLUMN `$column` $definition");
        }
    }
    foreach ([
        ['multi', 'ip_hash', '(`universe`, `ip_epoch`, `ip_hash`)'],
        ['users', 'universe_ip_hash', '(`universe`, `user_ip_epoch`, `user_ip_hash`)'],
        ['users', 'universe_net_hash', '(`universe`, `user_ip_epoch`, `user_net_hash`)'],
    ] as [$table, $index, $columns]) {
        if (!$hasIndex($table, $index)) {
            $pdo->exec("ALTER TABLE `{$prefix}{$table}` ADD KEY `$index` $columns");
        }
    }

    // the pepper of the current epoch (the first one when the table is empty)
    $row = $pdo->query("SELECT `epoch`, `pepper` FROM $pepperTable ORDER BY `epoch` DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $pdo->prepare("INSERT INTO $pepperTable (`epoch`, `pepper`, `created`) VALUES (1, :p, :t)")->execute([
            ':p' => bin2hex(random_bytes(32)),
            ':t' => time(),
        ]);
        $row = [
            'epoch'  => 1,
            'pepper' => $pdo->query("SELECT `pepper` FROM $pepperTable WHERE `epoch` = 1")->fetchColumn(),
        ];
    }
    $epoch = (int) $row['epoch'];
    $pepper = (string) $row['pepper'];

    $backfill = static function (string $table, string $key, string $ipColumn, string $hashColumn, string $netColumn, string $epochColumn, string $where) use ($pdo, $epoch, $pepper): int {
        $update = $pdo->prepare("UPDATE `$table` SET `$hashColumn` = :h, `$netColumn` = :n, `$epochColumn` = :e WHERE `$key` = :id");
        $count = 0;
        foreach ($pdo->query("SELECT `$key`, `$ipColumn` FROM `$table` WHERE $where")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hash = App\Game\Privacy\IpPseudonymizer::hashWith($pepper, (string) $r[$ipColumn]);
            if ($hash === '') {
                continue;
            }
            $update->execute([
                ':h'  => $hash,
                ':n'  => App\Game\Privacy\IpPseudonymizer::prefixHashWith($pepper, (string) $r[$ipColumn]),
                ':e'  => $epoch,
                ':id' => $r[$key],
            ]);
            $count++;
        }

        return $count;
    };

    $multiRows = $backfill($prefix . 'multi', 'multiID', 'multi_ip', 'ip_hash', 'net_hash', 'ip_epoch', "`multi_ip` NOT IN ('', 'cleared') AND `ip_hash` = ''");
    $userRows = $backfill($prefix . 'users', 'id', 'user_lastip', 'user_ip_hash', 'user_net_hash', 'user_ip_epoch', "`user_lastip` <> '' AND `user_ip_hash` = ''");
    $pdo->exec("UPDATE $multi SET `multi_ip` = '' WHERE `multi_ip` <> ''");

    echo sprintf('IP hashes backfilled: %d multi rows, %d players; raw multi_ip cleared', $multiRows, $userRows), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
