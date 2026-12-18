<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Account;

use App\Game\Core\Database;

/**
 * Account sittings for the data export: the sittings the account granted (with the player, the sitter's account name, the
 * note and the full action log) and the sittings it performed for others (period, revocation and its own actions, but
 * not the owner, the player or the note: those are the other account's private data).
 */
final class SittingSections implements DataExportSection
{
    public function __construct(private readonly Database $db) {}

    public function scope(): string
    {
        return 'account';
    }

    /** @return array<string, mixed> */
    public function collect(int $id): array
    {
        $granted = $this->db->select(
            'SELECT s.`id`, s.`universe`, u.`username` AS player, a.`accountname` AS sitter, s.`starts`, s.`ends`, s.`created`, s.`revoked_at`, s.`note`
             FROM %%SITTINGS%% s LEFT JOIN %%USERS%% u ON u.`id` = s.`player_id` LEFT JOIN %%ACCOUNTS%% a ON a.`id` = s.`sitter_account`
             WHERE s.`owner_account` = :a ORDER BY s.`starts`, s.`id`;',
            [':a' => $id],
        );
        $performed = $this->db->select(
            'SELECT `id`, `universe`, `starts`, `ends`, `created`, `revoked_at` FROM %%SITTINGS%% WHERE `sitter_account` = :a ORDER BY `starts`, `id`;',
            [':a' => $id],
        );

        return [
            'sittings_granted'   => $this->withLog($granted),
            'sittings_performed' => $this->withLog($performed),
        ];
    }

    /**
     * Adds the action log to every sitting row (the internal id stays out of the document).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withLog(array $rows): array
    {
        foreach ($rows as &$row) {
            $row['log'] = $this->db->select('SELECT `time`, `action` FROM %%SITTING_LOG%% WHERE `sitting_id` = :s ORDER BY `time`, `id`;', [':s' => $row['id']]);
            unset($row['id']);
        }

        return $rows;
    }
}
