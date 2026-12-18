<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\Singleton;

/**
 * Purpose-bound, logged access to sensitive admin views (raw IPs, the page log, private messages). The data is hidden
 * by default; a viewer reveals it for one player and one data type by giving a reason of at least MIN_REASON characters
 * or a reference (open review, ticket or sanction of that player). Each reveal writes one AdminAudit row with the reason
 * and the target and opens a grant that lasts GRANT_SECONDS for that player and data type. Grants live in the Symfony
 * session (or in memory without a request session, e.g. in the console).
 */
class SensitiveAccess
{
    use GameUtilities;

    public const TYPE_IP = 'ip';
    public const TYPE_PAGE_LOG = 'page_log';
    public const TYPE_MESSAGES = 'messages';
    /** raw IP of a pending activation (accounts_valid); the "target" is the activation id */
    public const TYPE_VALID_IP = 'valid_ip';

    /** audit action written when the grant of a data type is opened */
    public const ACTIONS = [
        self::TYPE_IP       => AdminAudit::REVEAL_IP,
        self::TYPE_PAGE_LOG => AdminAudit::READ_PAGE_LOG,
        self::TYPE_MESSAGES => AdminAudit::READ_MESSAGES,
        self::TYPE_VALID_IP => AdminAudit::REVEAL_IP,
    ];

    public const MIN_REASON = 10;
    public const GRANT_SECONDS = 1800;
    public const REF_TYPES = ['review', 'ticket', 'sanction'];

    private const SESSION_KEY = 'sensitive_grants';

    /** @var array<string, int> grants of a request without session: "type:target" => expiry */
    private array $memory = [];

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
    ) {}

    /**
     * Opens a grant. A valid reference wins over the free reason; without one the reason needs MIN_REASON characters.
     *
     * @param string $refType review, ticket or sanction (anything else counts as no reference)
     * @return array{ok: bool, error: string} error is a translation key of the admin domain ('' on success)
     */
    public function requireReason(string $type, int $targetId, string $reason, string $refType = '', int $refId = 0): array
    {
        if (!isset(self::ACTIONS[$type]) || $targetId <= 0) {
            return ['ok' => false, 'error' => 'acc_error_target'];
        }
        $reason = trim($reason);
        $ref = null;
        if ($type !== self::TYPE_VALID_IP && $refId > 0 && in_array($refType, self::REF_TYPES, true)) {
            if (!$this->referenceBelongsTo($refType, $refId, $targetId)) {
                return ['ok' => false, 'error' => 'acc_error_reference'];
            }
            $ref = $refType . ' #' . $refId;
        }
        if ($ref === null && mb_strlen($reason) < self::MIN_REASON) {
            return ['ok' => false, 'error' => 'acc_error_reason'];
        }

        $this->adminAudit()->record(
            self::ACTIONS[$type],
            $type === self::TYPE_VALID_IP ? null : $targetId,
            $type === self::TYPE_VALID_IP ? ['type' => 'ip', 'activation' => $targetId] : [
                'type'      => $type,
                'reference' => $ref,
            ],
            trim(($ref ?? '') . ($ref !== null && $reason !== '' ? ': ' : '') . $reason),
        );
        $grants = $this->grants();
        $grants[$type . ':' . $targetId] = $this->state->runtime->timestamp + self::GRANT_SECONDS;
        $this->storeGrants($grants);

        return ['ok' => true, 'error' => ''];
    }

    /** Does the viewer hold a live grant for this data type and player? */
    public function hasGrant(string $type, int $targetId): bool
    {
        return ($this->grants()[$type . ':' . $targetId] ?? 0) > $this->state->runtime->timestamp;
    }

    /**
     * Player ids with a live grant of the data type.
     *
     * @return list<int>
     */
    public function grantedTargets(string $type): array
    {
        $ids = [];
        foreach ($this->grants() as $key => $expires) {
            [$grantType, $id] = explode(':', $key) + [1 => '0'];
            if ($grantType === $type && $expires > $this->state->runtime->timestamp) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /** Marks an IP as hidden: the last two IPv4 groups stay, IPv6 keeps the last group. */
    public function maskIp(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }
        $parts = explode('.', $ip);
        if (count($parts) === 4) {
            return '•••.•••.' . $parts[2] . '.' . $parts[3];
        }
        $parts = explode(':', $ip);

        return '••••:••••:…:' . array_last($parts);
    }

    /** The IP of a player as shown to the viewer: raw with a live grant, masked otherwise. */
    public function ipFor(int $userId, string $ip): string
    {
        return $this->hasGrant(self::TYPE_IP, $userId) ? $ip : $this->maskIp($ip);
    }

    /**
     * References the viewer may name for a player: his open reviews, open tickets and sanctions (newest first).
     *
     * @return list<array{type: string, id: int}>
     */
    public function references(int $userId): array
    {
        $refs = [];
        $queries = [
            'review'   => 'SELECT `id` AS ref FROM %%ABUSE_REVIEWS%% WHERE `status` = \'open\' AND (`user_a` = :u OR `user_b` = :u2) ORDER BY `id` DESC LIMIT 5;',
            'ticket'   => 'SELECT `ticketID` AS ref FROM %%TICKETS%% WHERE `ownerID` = :u AND `status` <> 2 ORDER BY `ticketID` DESC LIMIT 5;',
            'sanction' => 'SELECT `id` AS ref FROM %%SANCTIONS%% WHERE `user_id` = :u ORDER BY `id` DESC LIMIT 5;',
        ];
        foreach ($queries as $type => $sql) {
            $params = [':u' => $userId] + ($type === 'review' ? [':u2' => $userId] : []);
            foreach ($this->db->select($sql, $params) as $row) {
                $refs[] = ['type' => $type, 'id' => (int) $row['ref']];
            }
        }

        return $refs;
    }

    /** Is the review, ticket or sanction about this player (open, for reviews and tickets)? */
    private function referenceBelongsTo(string $type, int $refId, int $userId): bool
    {
        foreach ($this->references($userId) as $ref) {
            if ($ref['type'] === $type && $ref['id'] === $refId) {
                return true;
            }
        }

        return false;
    }

    /**
     * The grants of this viewer, expired ones dropped.
     *
     * @return array<string, int>
     */
    private function grants(): array
    {
        try {
            $stored = $this->sessions()->symfonySession()->get(self::SESSION_KEY, []);
        } catch (\LogicException) {
            $stored = $this->memory;
        }
        $now = $this->state->runtime->timestamp;

        return array_filter(is_array($stored) ? $stored : [], static fn($expires): bool => (int) $expires > $now);
    }

    /** @param array<string, int> $grants */
    private function storeGrants(array $grants): void
    {
        try {
            $this->sessions()->symfonySession()->set(self::SESSION_KEY, $grants);
        } catch (\LogicException) {
            $this->memory = $grants;
        }
    }
}
