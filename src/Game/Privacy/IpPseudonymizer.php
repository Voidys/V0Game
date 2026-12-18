<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Privacy;

use App\Game\Core\Database;

/**
 * Pseudonymous IP matching: instead of the raw address the abuse tools compare HMAC-SHA256(pepper, address) ("same
 * connection") and HMAC-SHA256(pepper, /24 or /64 network) ("same network"), truncated to HASH_LENGTH hex characters.
 *
 * The pepper lives in the table IP_PEPPER (one row per epoch, only the current one is kept), created lazily with
 * random_bytes() on first use. It is stored in the database rather than config/game.php because it has to be rotated at
 * runtime and the web process must not rewrite its own config file. Every hash is stored with the epoch it was made
 * in; hashes of different epochs never match. rotateIfDue() (daily cronjob) starts a new epoch every ROTATION_DAYS
 * days and deletes the old pepper, so old links expire naturally.
 *
 * Collaborators: Database (IP_PEPPER, USERS on rotation).
 */
class IpPseudonymizer
{
    public const ROTATION_DAYS = 90;
    public const HASH_LENGTH = 32;

    /** @var array{epoch: int, pepper: string}|null the current pepper of this instance */
    private ?array $current = null;

    public function __construct(
        private readonly Database $db,
    ) {}

    /** The current epoch number (creates the first pepper when none exists). */
    public function epoch(): int
    {
        return $this->current()['epoch'];
    }

    /** HMAC of the normalised address in the current epoch, '' when it is not an IP address. */
    public function hash(string $ip): string
    {
        return self::hashWith($this->current()['pepper'], $ip);
    }

    /** HMAC of the /24 (IPv4) or /64 (IPv6) network of the address in the current epoch, '' when it is not an IP address. */
    public function prefixHash(string $ip): string
    {
        return self::prefixHashWith($this->current()['pepper'], $ip);
    }

    /** HMAC of the normalised address with the given pepper, '' when it is not an IP address (also used by the migration). */
    public static function hashWith(string $pepper, string $ip): string
    {
        $packed = self::pack($ip);

        return $packed === null ? '' : self::hmac($pepper, $packed);
    }

    /** HMAC of the /24 or /64 network of the address with the given pepper, '' when it is not an IP address. */
    public static function prefixHashWith(string $pepper, string $ip): string
    {
        $packed = self::pack($ip);
        if ($packed === null) {
            return '';
        }

        return self::hmac($pepper, 'net:' . substr($packed, 0, strlen($packed) === 4 ? 3 : 8));
    }

    /**
     * Everything stored for an address.
     *
     * @return array{ip_hash: string, net_hash: string, epoch: int}
     */
    public function describe(string $ip): array
    {
        return [
            'ip_hash'  => $this->hash($ip),
            'net_hash' => $this->prefixHash($ip),
            'epoch'    => $this->epoch(),
        ];
    }

    /**
     * Starts a new epoch when the current pepper is older than ROTATION_DAYS: stores a new pepper, deletes the old ones
     * and clears the player hashes of older epochs (they can no longer match anything).
     *
     * @return bool whether a rotation happened
     */
    public function rotateIfDue(int $now): bool
    {
        $current = $this->current();
        $created = (int) $this->db->selectSingle('SELECT `created` FROM %%IP_PEPPER%% WHERE `epoch` = :e;', [':e' => $current['epoch']], 'created');
        if ($created > $now - self::ROTATION_DAYS * 86400) {
            return false;
        }

        $epoch = $current['epoch'] + 1;
        $this->db->insert('INSERT IGNORE INTO %%IP_PEPPER%% SET `epoch` = :e, `pepper` = :p, `created` = :t;', [
            ':e' => $epoch,
            ':p' => bin2hex(random_bytes(32)),
            ':t' => $now,
        ]);
        $this->db->delete('DELETE FROM %%IP_PEPPER%% WHERE `epoch` < :e;', [':e' => $epoch]);
        $this->db->update("UPDATE %%USERS%% SET `user_ip_hash` = '', `user_net_hash` = '', `user_ip_hosting` = 0 WHERE `user_ip_epoch` <> :e;", [':e' => $epoch]);
        $this->current = null;

        return true;
    }

    /** @return array{epoch: int, pepper: string} */
    private function current(): array
    {
        if ($this->current !== null) {
            return $this->current;
        }

        $sql = 'SELECT `epoch`, `pepper` FROM %%IP_PEPPER%% ORDER BY `epoch` DESC LIMIT 1;';
        $row = $this->db->selectSingle($sql);
        if (empty($row)) {
            // INSERT IGNORE: a concurrent request may have created epoch 1 first, then its pepper is read below
            $this->db->insert('INSERT IGNORE INTO %%IP_PEPPER%% SET `epoch` = 1, `pepper` = :p, `created` = :t;', [
                ':p' => bin2hex(random_bytes(32)),
                ':t' => time(),
            ]);
            $row = $this->db->selectSingle($sql);
        }

        return $this->current = [
            'epoch'  => (int) $row['epoch'],
            'pepper' => (string) $row['pepper'],
        ];
    }

    private static function hmac(string $pepper, string $data): string
    {
        return substr(hash_hmac('sha256', $data, $pepper), 0, self::HASH_LENGTH);
    }

    /** The address as binary (4 or 16 bytes; IPv4-mapped IPv6 counts as IPv4), null when it is not an IP address. */
    private static function pack(string $ip): ?string
    {
        $packed = $ip === '' ? false : @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($packed, 12);
        }

        return $packed;
    }
}
